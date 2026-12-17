<?php

declare(strict_types=1);

use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Events\Infrastructure\OfficeEventBroadcast;
use App\Modules\Events\Infrastructure\RelayEventBroadcasts;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function eventData(array $overrides = []): EventData
{
    return new EventData(...array_merge([
        'type' => EventType::SystemAiPaused,
        'actor' => 'system',
        'summary' => 'AI paused by the owner',
        'source' => EventSource::Laravel,
    ], $overrides));
}

function broadcastSeqs(): array
{
    $seqs = [];
    EventBus::assertDispatched(OfficeEventBroadcast::class, function (OfficeEventBroadcast $b) use (&$seqs): bool {
        $seqs[] = $b->event['seq'];

        return true;
    });

    return $seqs;
}

beforeEach(fn () => EventBus::fake([OfficeEventBroadcast::class]));

it('appends events with increasing seq and returns the stored row', function (): void {
    $record = app(RecordEvent::class);
    $first = $record->handle(eventData());
    $second = $record->handle(eventData(['type' => EventType::SystemAiResumed, 'summary' => 'AI resumed']));

    expect($second->seq)->toBeGreaterThan($first->seq)
        ->and($second->present())->toMatchArray(['type' => 'system.ai_resumed', 'actor' => 'system', 'source' => 'laravel', 'client_id' => null]);
});

it('stores and broadcasts an event id only once', function (): void {
    $id = (string) Str::uuid7();
    $a = app(RecordEvent::class)->handle(eventData(['id' => $id]));
    $b = app(RecordEvent::class)->handle(eventData(['id' => $id, 'summary' => 'a redelivery with other text']));

    expect($b->seq)->toBe($a->seq)
        ->and($b->summary)->toBe('AI paused by the owner')
        ->and(asOwner(fn () => Event::query()->count()))->toBe(1)
        ->and(broadcastSeqs())->toBe([$a->seq]);
});

it('broadcasts only after commit, and never for a rolled-back write or savepoint', function (): void {
    DB::transaction(function (): void {
        app(RecordEvent::class)->handle(eventData());
        EventBus::assertNotDispatched(OfficeEventBroadcast::class);
    });
    EventBus::assertDispatchedTimes(OfficeEventBroadcast::class, 1);

    try {
        DB::transaction(function (): void {
            app(RecordEvent::class)->handle(eventData());
            throw new RuntimeException('caller failed after recording');
        });
    } catch (RuntimeException) {
    }

    DB::transaction(function (): void {
        try {
            DB::transaction(function (): void {
                app(RecordEvent::class)->handle(eventData(['summary' => 'inside a savepoint']));
                throw new RuntimeException('inner step failed');
            });
        } catch (RuntimeException) {
        }
    });

    expect(asOwner(fn () => Event::query()->pluck('summary')->all()))->toBe(['AI paused by the owner'])
        ->and(broadcastSeqs())->toHaveCount(1);
});

it('relays events whose broadcast dispatch was lost, once, in order', function (): void {
    Queue::fake(); // simulate a lost post-commit dispatch: the relay never runs
    $seqs = [app(RecordEvent::class)->handle(eventData())->seq, app(RecordEvent::class)->handle(eventData(['summary' => 'second']))->seq];
    EventBus::assertNotDispatched(OfficeEventBroadcast::class);

    (new RelayEventBroadcasts)->handle(app(DatabaseScope::class));
    (new RelayEventBroadcasts)->handle(app(DatabaseScope::class));

    expect(broadcastSeqs())->toBe($seqs)
        ->and(asOwner(fn () => SystemFlag::query()->find(RelayEventBroadcasts::CURSOR_KEY)?->value))->toBe(['seq' => $seqs[1]]);
});

it('broadcasts on the office and run channels with the backfill row shape', function (): void {
    $client = makeClient('Client A');
    $run = makeRun($client);
    $event = app(RecordEvent::class)->handle(eventData([
        'type' => EventType::RunCreated, 'summary' => 'Run created', 'runId' => $run->id, 'clientId' => ClientId::fromString($client->id),
    ]));

    EventBus::assertDispatched(OfficeEventBroadcast::class, fn (OfficeEventBroadcast $b): bool => array_map(fn ($c) => $c->name, $b->broadcastOn()) === ['private-office', "private-run.{$run->id}"]
        && json_encode($b->broadcastWith()) === json_encode($event->present())
        && $b->broadcastAs() === 'office.event');
});

it('encodes an empty payload as a JSON object', function (): void {
    $event = app(RecordEvent::class)->handle(eventData());

    expect(json_encode($event->present()))->toContain('"payload":{}');
});

it('sizes broadcasts by the real publish request, so quote-heavy and Kurdish payloads stay under Reverb limits', function (array $payload): void {
    $event = app(RecordEvent::class)->handle(eventData(['payload' => $payload]));
    $message = RelayEventBroadcasts::message($event);

    expect(RelayEventBroadcasts::publishBodyBytes($message))->toBeLessThanOrEqual(RelayEventBroadcasts::MAX_PUBLISH_BODY_BYTES)
        ->and($message['seq'])->toBe($event->seq);
})->with([
    'quote heavy, about 4.5 KB once encoded' => [['q' => array_fill(0, 300, 'a"b\\c')]],
    'Kurdish text, about 7.9 KB once encoded' => [['text' => str_repeat('ڕێکلامی نوێ ', 360)]],
    'large blob' => [['blob' => str_repeat('x', 20_000)]],
]);

it('keeps small payloads and marks only oversized ones as omitted', function (): void {
    $small = RelayEventBroadcasts::message(app(RecordEvent::class)->handle(eventData(['payload' => ['ok' => true]])));
    $large = RelayEventBroadcasts::message(app(RecordEvent::class)->handle(eventData(['payload' => ['text' => str_repeat('ڕێکلامی نوێ ', 360)]])));

    expect($small)->not->toHaveKey('payload_omitted')
        ->and($large['payload_omitted'])->toBeTrue();
});

it('keeps nested empty objects as objects', function (): void {
    $event = app(RecordEvent::class)->handle(eventData(['payload' => ['input' => new stdClass, 'list' => []]]));

    $json = (string) json_encode($event->present()['payload']); // jsonb may reorder keys
    expect($json)->toContain('"input":{}')->toContain('"list":[]');
});

it('restores the caller lock_timeout after taking the ordering lock', function (): void {
    DB::statement("set lock_timeout = '7s'");
    app(RecordEvent::class)->handle(eventData());

    expect(DB::selectOne("select current_setting('lock_timeout') as v")->v)->toBe('7s');
    DB::statement('reset lock_timeout');
});

describe('relay under broadcaster failures', function (): void {
    /** Swaps in a broadcaster that rejects messages over $limit bytes, or every message when $down. */
    function limitedBroadcaster(int $limit, bool $down = false): ArrayObject
    {
        $sent = new ArrayObject;
        Broadcast::extend('limited', fn () => new class($limit, $down, $sent) extends Broadcaster
        {
            public function __construct(private int $limit, private bool $down, private ArrayObject $sent) {}

            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                if ($this->down || strlen((string) json_encode($payload)) > $this->limit) {
                    throw new BroadcastException('rejected');
                }
                $this->sent[] = $payload;
            }
        });
        config(['broadcasting.connections.limited' => ['driver' => 'limited'], 'broadcasting.default' => 'limited']);
        Broadcast::purge('limited');

        return $sent;
    }

    beforeEach(function (): void {
        EventBus::fake([]); // let broadcasts reach the swapped broadcaster
        EventBus::swap(new Dispatcher(app()));
        Queue::fake();      // run the relay by hand
    });

    it('sends a rejected event as a stub and moves on', function (): void {
        $sent = limitedBroadcaster(limit: 600);
        $big = app(RecordEvent::class)->handle(eventData(['payload' => ['note' => str_repeat('a', 2_000)]]))->seq;
        $next = app(RecordEvent::class)->handle(eventData(['summary' => 'next']))->seq;

        (new RelayEventBroadcasts)->handle(app(DatabaseScope::class));

        expect(array_column($sent->getArrayCopy(), 'seq'))->toBe([$big, $next])
            ->and($sent[0]['payload_omitted'])->toBeTrue()
            ->and(asOwner(fn () => SystemFlag::query()->find(RelayEventBroadcasts::CURSOR_KEY)?->value))->toBe(['seq' => $next]);
    });

    it('stops at the last success when the broadcaster is down, then resumes', function (): void {
        limitedBroadcaster(limit: 100_000, down: true);
        $first = app(RecordEvent::class)->handle(eventData())->seq;

        expect(fn () => (new RelayEventBroadcasts)->handle(app(DatabaseScope::class)))
            ->toThrow(RuntimeException::class, 'could not reach the broadcaster');
        expect(asOwner(fn () => SystemFlag::query()->find(RelayEventBroadcasts::CURSOR_KEY)?->value))->toBe(['seq' => 0]);

        $sent = limitedBroadcaster(limit: 100_000);
        (new RelayEventBroadcasts)->handle(app(DatabaseScope::class));
        expect(array_column($sent->getArrayCopy(), 'seq'))->toBe([$first]);
    });
});

it('releases its unique lock when processing starts, so a dispatch during a run is not dropped', function (): void {
    expect(new RelayEventBroadcasts)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('makes a second event writer wait until the first commits, so seq order is commit order', function (): void {
    app(RecordEvent::class)->handle(eventData()); // holds the ordering lock inside the open test transaction

    $other = secondConnection();
    $other->beginTransaction();
    try {
        $other->statement("set local lock_timeout = '200ms'");
        expect(fn () => $other->select('select pg_advisory_xact_lock(?)', [RecordEvent::ORDER_LOCK]))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $other->rollBack();
        $other->disconnect();
    }
});

it('rejects events that break the protocol', function (array $overrides, string $message): void {
    expect(fn () => eventData($overrides))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'actor' => [['actor' => 'admin'], 'Invalid actor'],
    'empty summary' => [['summary' => ''], 'Summary'],
    'long summary' => [['summary' => str_repeat('x', 201)], 'Summary'],
    'run id' => [['runId' => 'not-a-uuid'], 'run id'],
    'role key' => [['roleKey' => 'Researcher'], 'role_key'],
    'payload size' => [['payload' => ['x' => str_repeat('y', 70_000)]], 'Payload'],
]);

it('keeps events append-only for the runtime role', function (): void {
    app(RecordEvent::class)->handle(eventData());

    expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::update("update events set summary = 'x'"))))
        ->toThrow(QueryException::class, 'permission denied');
});
