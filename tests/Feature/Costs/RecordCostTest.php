<?php

declare(strict_types=1);

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Application\RecordImageCost;
use App\Modules\Costs\Application\RecordStepCompletionCosts;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Costs\Infrastructure\CostLedgerEntry;
use App\Modules\Shared\Contracts\ImageRecordPayload;
use App\Modules\Shared\Contracts\StepCompletePayload;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->client = makeClient('Client A');
    $this->run = makeRun($this->client);
    $this->step = asOwner(fn () => RunStep::query()->create(['run_id' => $this->run->id, 'key' => 'research', 'role_key' => 'researcher', 'status' => 'running']));
});

function cost(string $key, string $usd, ?string $stepId): CostEntry
{
    return new CostEntry(provider: 'anthropic', model: 'claude-sonnet-5-5', operation: 'agent.step', usdEstimate: Usd::of($usd), idempotencyKey: $key, stepId: $stepId);
}

it('records a cost under the step client and refreshes step and run totals from the ledger', function (): void {
    app(RecordCost::class)->handle(cost('step:a:1', '0.25', $this->step->id));
    app(RecordCost::class)->handle(cost('step:a:2', '0.10', $this->step->id));

    asOwner(function (): void {
        $row = CostLedgerEntry::query()->where('idempotency_key', 'step:a:1')->sole();
        expect([$row->client_id, $row->run_id, $row->usd_estimate])->toBe([$this->client->id, $this->run->id, '0.250000'])
            ->and(RunStep::query()->find($this->step->id)?->cost_usd)->toBe('0.350000')
            ->and(WorkflowRun::query()->find($this->run->id)?->cost_usd)->toBe('0.350000');
    });
});

it('records an idempotency key once', function (): void {
    $first = app(RecordCost::class)->handle(cost('step:dup:1', '0.25', $this->step->id));
    $again = app(RecordCost::class)->handle(cost('step:dup:1', '0.25', $this->step->id)); // a redelivery

    expect($again->id)->toBe($first->id)
        ->and(asOwner(fn () => CostLedgerEntry::query()->count()))->toBe(1)
        ->and(asOwner(fn () => WorkflowRun::query()->find($this->run->id)?->cost_usd))->toBe('0.250000');
});

it('records one row per model from a completion payload, once per SDK session', function (): void {
    $payload = StepCompletePayload::fromArray(contractFixture('step_complete'));
    app(RecordStepCompletionCosts::class)->handle($this->step, $payload);
    app(RecordStepCompletionCosts::class)->handle($this->step, $payload); // a retried completion

    $retry = StepCompletePayload::fromArray(['session_id' => 'session-of-attempt-2'] + contractFixture('step_complete'));
    app(RecordStepCompletionCosts::class)->handle($this->step, $retry); // a new attempt is a new session

    $session = $payload->sessionId;
    asOwner(function () use ($session): void {
        expect(CostLedgerEntry::query()->orderBy('idempotency_key')->pluck('idempotency_key')->all())->toBe([
            "step:{$this->step->id}:session:{$session}:model:claude-haiku-5-5",
            "step:{$this->step->id}:session:{$session}:model:claude-sonnet-5-5",
            "step:{$this->step->id}:session:session-of-attempt-2:model:claude-haiku-5-5",
            "step:{$this->step->id}:session:session-of-attempt-2:model:claude-sonnet-5-5",
        ])->and(WorkflowRun::query()->find($this->run->id)?->cost_usd)->toBe('0.190600');
    });
});

it('records an SDK total that the per-model map does not cover', function (): void {
    $payload = StepCompletePayload::fromArray(['model_usage' => [], 'total_cost_usd_estimate' => 0.4] + contractFixture('step_complete'));
    app(RecordStepCompletionCosts::class)->handle($this->step, $payload);

    $partial = StepCompletePayload::fromArray(['session_id' => 's2', 'total_cost_usd_estimate' => 0.1953] + contractFixture('step_complete'));
    app(RecordStepCompletionCosts::class)->handle($this->step, $partial);

    asOwner(function (): void {
        $unattributed = CostLedgerEntry::query()->where('operation', 'agent.step.unattributed')->orderBy('usd_estimate')->pluck('usd_estimate')->all();
        expect($unattributed)->toBe(['0.100000', '0.400000'])
            ->and(WorkflowRun::query()->find($this->run->id)?->cost_usd)->toBe('0.595300');
    });
});

it('refuses an idempotency key reused for a different operation', function (): void {
    app(RecordCost::class)->handle(cost('step:k:1', '0.25', $this->step->id));

    expect(fn () => app(RecordCost::class)->handle(cost('step:k:1', '0.30', $this->step->id)))
        ->toThrow(IdempotencyConflict::class);
});

it('stores occurred_at in UTC with microseconds whatever offset the caller used', function (): void {
    $at = CarbonImmutable::parse('2026-11-02T03:00:00.123456+03:00');
    app(RecordCost::class)->handle(new CostEntry(provider: 'anthropic', model: 'm', operation: 'agent.step', usdEstimate: Usd::of('0.1'), idempotencyKey: 'step:tz:1', stepId: $this->step->id, occurredAt: $at));

    $raw = asOwner(fn () => DB::selectOne("select to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') as v from cost_ledger")->v);
    expect($raw)->toBe('2026-11-02 00:00:00.123456');
});

it('locks the step and then the run before writing, so concurrent totals cannot drift', function (): void {
    DB::enableQueryLog();
    app(RecordCost::class)->handle(cost('step:lock:1', '0.10', $this->step->id));
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $stepLock = array_key_first(array_filter($queries, fn (string $q) => str_contains($q, 'from "run_steps"') && str_contains($q, 'for no key update')));
    $runLock = array_key_first(array_filter($queries, fn (string $q) => str_contains($q, 'from "workflow_runs"') && str_contains($q, 'for no key update')));
    $insert = array_key_first(array_filter($queries, fn (string $q) => str_contains($q, 'insert into "cost_ledger"')));
    expect($stepLock)->not->toBeNull()->and($runLock)->not->toBeNull()
        ->and($stepLock)->toBeLessThan($runLock)
        ->and($runLock)->toBeLessThan($insert);
});

it('records an image cost from the image tool payload', function (): void {
    $data = array_replace(contractFixture('image_record'), ['step_id' => $this->step->id]);
    $row = app(RecordImageCost::class)->handle(ImageRecordPayload::fromArray($data));

    expect([$row->provider, $row->operation, $row->images, $row->output_tokens, $row->usd_estimate, $row->client_id])
        ->toBe(['openai', 'image.generate', 1, 4160, '0.125060', $this->client->id]);
});

it('refuses a cost for an unknown step', function (): void {
    expect(fn () => app(RecordCost::class)->handle(cost('step:x:1', '0.1', '01a19a60-286c-72ab-983e-9f11ae128ea9')))
        ->toThrow(InvalidArgumentException::class, 'Unknown step');
});

it('keeps each client\'s ledger rows invisible to other clients', function (): void {
    app(RecordCost::class)->handle(cost('step:rls:1', '0.5', $this->step->id));
    $other = makeClient('Client B');

    $seen = app(DatabaseScope::class)->runAsClient(ClientId::fromString($other->id), fn () => DB::select('select id from cost_ledger'));
    expect($seen)->toBe([]);
});
