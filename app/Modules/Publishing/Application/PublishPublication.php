<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Application;

use App\Modules\Calendar\Infrastructure\WorkItem;
use App\Modules\Events\Domain\EventType;
use App\Modules\Integrations\Application\ResolveMode;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Integrations\Infrastructure\PlatformApp;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Domain\PublishHeld;
use App\Modules\Publishing\Domain\PublishRequest;
use App\Modules\Publishing\Domain\TransportFailure;
use App\Modules\Publishing\Infrastructure\Adapters\YouTubeAdapter;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * W9 "adapter call". The order is fixed and every step is in this class:
 *
 *  1. row lock; only `scheduled` (or a resumed `publishing`) rows proceed;
 *  2. emergency stop, then approval or standing policy within its ceiling (PublishGate);
 *  3. mode (ResolveMode). In test mode the adapter's plan is recorded as `would_send`, the status
 *     becomes `test_recorded` and no adapter is called;
 *  4. live: the adapter runs with the stored container id (resume), so a retry never creates a
 *     second post; only a `TransportFailure` is rethrown for retry.
 *
 * Safe to run twice: a per-publication lock and the status machine make the second run a no-op.
 */
final readonly class PublishPublication
{
    public function __construct(private DatabaseScope $scope, private PublishGate $gate, private ResolveMode $mode, private AdapterRegistry $adapters, private PublishEvents $events, private EmergencyStop $stop) {}

    public function handle(string $publicationId): ?Publication
    {
        $lock = Cache::lock("publish:{$publicationId}", 900);
        if (! $lock->get()) {
            return null;
        }
        try {
            $prepared = $this->scope->runAsOwner(fn (): Publication|array => DB::transaction(fn (): Publication|array => $this->prepare($publicationId)));
            if ($prepared instanceof Publication) {
                return $prepared;
            }

            return $this->scope->runAsOwner(fn (): Publication => $this->callPlatform($prepared['publication'], $prepared['account']));
        } finally {
            $lock->release();
        }
    }

    /** Marks a publication whose retries are exhausted as failed. */
    public function fail(string $publicationId, string $error): void
    {
        $this->scope->runAsOwner(fn () => DB::transaction(function () use ($publicationId, $error): void {
            $p = Publication::query()->lockForUpdate()->find($publicationId);
            if ($p instanceof Publication && in_array($p->status, ['scheduled', 'publishing'], true)) {
                $p->update(['status' => 'failed', 'last_error' => mb_substr($error, 0, 500)]);
                $this->events->record($p, EventType::PublishFailed, 'Publishing failed after retries', ['error_class' => 'transport'], 'system', 'final');
            }
        }));
    }

    /** @return Publication|array{publication: Publication, account: ConnectedAccount} a finished row, or the row to send live */
    private function prepare(string $id): Publication|array
    {
        $p = Publication::query()->lockForUpdate()->findOrFail($id);
        if (! in_array($p->status, ['scheduled', 'publishing'], true)) {
            return $p;
        }
        $reason = $this->gate->blockedReason($p);
        if ($reason === 'paused') {
            // Stays scheduled: it goes out when the owner resumes. Recorded once.
            $this->events->record($p, EventType::PublishBlocked, 'Publishing held by the emergency stop', ['reason' => 'paused'], 'system', 'paused');

            return $p;
        }
        if ($reason !== null) {
            $p->update(['status' => 'blocked', 'last_error' => $reason]);
            $this->events->record($p, EventType::PublishBlocked, "Publishing blocked: {$reason}", ['reason' => $reason], 'system', $reason);

            return $p;
        }
        $account = ConnectedAccount::query()->find($p->account_id);
        if (! $account instanceof ConnectedAccount) {
            $p->update(['status' => 'failed', 'last_error' => 'account_missing']);
            $this->events->record($p, EventType::PublishFailed, 'The connected account no longer exists', ['error_class' => 'account'], 'system', 'account');

            return $p;
        }
        $decision = $this->mode->forAccount($account);
        $adapter = $this->adapters->for($p->platformEnum());
        if (! $decision->live) {
            $plan = $adapter->plan($this->request($p, $account));
            $p->update(['status' => 'test_recorded', 'mode' => 'test', 'mode_reason' => $decision->reason, 'would_send' => $plan, 'last_error' => null]);
            $this->events->record($p, EventType::PublishTestRecorded, 'Test mode: recorded what would be sent, nothing was posted', ['reason' => $decision->reason, 'steps' => count($plan)]);

            return $p;
        }
        if ($account->token_expires_at !== null && $account->token_expires_at->isPast()) {
            $p->update(['status' => 'failed', 'mode' => 'live', 'last_error' => 'token_expired']);
            $this->events->record($p, EventType::PublishFailed, 'The account token has expired; reconnect the account', ['error_class' => 'token_expired'], 'system', 'token');

            return $p;
        }
        if ($p->platform === 'youtube' && $this->youtubeUploadsToday($p) >= YouTubeAdapter::MAX_UPLOADS_PER_DAY) {
            $p->update(['status' => 'blocked', 'mode' => 'live', 'last_error' => 'quota']);
            $this->events->record($p, EventType::PublishBlocked, 'YouTube upload quota for the day is used up', ['reason' => 'quota'], 'system', 'quota');

            return $p;
        }
        $p->update(['status' => 'publishing', 'mode' => 'live', 'mode_reason' => null, 'attempts' => $p->attempts + 1]);

        return ['publication' => $p, 'account' => $account];
    }

    private function callPlatform(Publication $p, ConnectedAccount $account): Publication
    {
        $adapter = $this->adapters->for($p->platformEnum());
        $token = $account->accessToken();
        if ($token === null) {
            return $this->finish($p, 'failed', ['last_error' => 'no_token'], EventType::PublishFailed, 'No token is stored for this account', ['error_class' => 'no_token']);
        }
        try {
            $outcome = $adapter->publish(
                $this->request($p, $account), $token, $p->container_id,
                function (string $containerId) use ($p): void {
                    $p->update(['container_id' => $containerId]);
                },
                function () use ($p): void {
                    // Review M2: the stop may have been set after the gate; re-read it right before the public call.
                    if ($this->stop->activeFor($p->client_id) !== null) {
                        throw new PublishHeld('paused');
                    }
                },
            );
        } catch (PublishHeld) {
            $p->update(['status' => 'scheduled', 'last_error' => null]);
            $this->events->record($p, EventType::PublishBlocked, 'Publishing held by the emergency stop', ['reason' => 'paused'], 'system', 'paused');

            return $p;
        } catch (TransportFailure $e) {
            $p->update(['status' => 'scheduled', 'last_error' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        } catch (PlatformRejected $e) {
            return $this->finish($p, 'failed', ['last_error' => mb_substr($e->getMessage(), 0, 500)], EventType::PublishFailed, 'The platform rejected the post', ['error_class' => 'platform_rejected']);
        }
        $now = CarbonImmutable::now();
        $this->scope->runAsOwner(fn () => WorkItem::query()->where('client_id', $p->client_id)->whereKey($p->work_item_id)->whereIn('status', ['scheduled', 'in_progress'])->update(['status' => 'done']));

        return $this->finish($p, 'published', ['external_post_id' => $outcome->externalPostId, 'published_at' => $now, 'last_error' => null], EventType::PublishCompleted, 'Published to '.$p->platformEnum()->label(), ['external_post_id' => $outcome->externalPostId]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $payload
     */
    private function finish(Publication $p, string $status, array $attributes, EventType $event, string $summary, array $payload): Publication
    {
        return DB::transaction(function () use ($p, $status, $attributes, $event, $summary, $payload): Publication {
            $p->update(['status' => $status] + $attributes);
            $this->events->record($p, $event, $summary, $payload);

            return $p;
        });
    }

    private function request(Publication $p, ConnectedAccount $account): PublishRequest
    {
        $audited = false;
        if ($p->platform === 'tiktok') {
            $app = PlatformApp::query()->find('tiktok');
            $audited = $app instanceof PlatformApp && $app->audit_passed;
        }

        return new PublishRequest($account->external_id ?? '<account id>', $p->format, $p->caption, $p->media, $p->scheduled_for, $audited ? 'PUBLIC_TO_EVERYONE' : 'SELF_ONLY');
    }

    private function youtubeUploadsToday(Publication $p): int
    {
        $start = CarbonImmutable::now()->utc()->startOfDay();

        return Publication::query()->where('platform', 'youtube')->where('id', '<>', $p->id)->whereIn('status', ['publishing', 'published'])
            ->where('updated_at', '>=', $start)->count();
    }
}
