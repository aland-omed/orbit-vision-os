<?php

declare(strict_types=1);

namespace App\Modules\Ads\Application;

use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Events\Domain\EventType;
use App\Modules\Integrations\Application\ResolveMode;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Policy\Application\EmergencyStop;
use App\Modules\Publishing\Domain\PlatformRejected;
use App\Modules\Publishing\Domain\TransportFailure;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies an approved ad change, in this order: emergency stop, approval row `approved`, ceiling and
 * policy again (the numbers may have changed since the proposal), then the rollback record, then
 * mode. Unless the account is live for writes (`writes_enabled`, `ORBIT_ADS_WRITES_LIVE`, a connected
 * non-test account with an approved app), the change ends `test_recorded` with the request plan and
 * nothing is sent. Safe to run twice: only an `approved` change proceeds.
 */
final readonly class ApplyAdChange
{
    public function __construct(private DatabaseScope $scope, private EmergencyStop $stop, private AdCeilings $ceilings, private ResolveMode $mode, private AdsGateways $gateways, private AdEvents $events) {}

    /** @throws Refusal */
    public function handle(string $clientId, string $changeId, string $actor): AdChange
    {
        $prepared = $this->scope->runAsOwner(fn (): AdChange|array => DB::transaction(fn (): AdChange|array => $this->prepare($clientId, $changeId, $actor)));
        if ($prepared instanceof AdChange) {
            return $prepared;
        }

        return $this->scope->runAsOwner(fn (): AdChange => $this->send($prepared['change'], $prepared['account'], $prepared['campaign'], $prepared['connected'], $actor));
    }

    /** @return AdChange|array{change: AdChange, account: AdAccount, campaign: AdCampaign, connected: ConnectedAccount} */
    private function prepare(string $clientId, string $changeId, string $actor): AdChange|array
    {
        $change = AdChange::query()->where('client_id', $clientId)->lockForUpdate()->find($changeId);
        if (! $change instanceof AdChange) {
            throw new Refusal('not_found', 'Not found.', 404);
        }
        // `applying` is another worker mid-send (or a send whose outcome is unknown): never send twice.
        if (in_array($change->status, ['applying', 'applied', 'test_recorded'], true)) {
            return $change;
        }
        if ($this->stop->activeFor($clientId) !== null) {
            throw new Refusal('paused', 'The emergency stop is on; no ad change is applied.', 409);
        }
        $approval = $change->approval_id === null ? null : ExternalApproval::query()->find($change->approval_id);
        if ($change->status !== 'approved' || ! $approval instanceof ExternalApproval || ! $approval->isApproved() || $approval->subject_id !== $change->id || $approval->client_id !== $clientId) {
            throw new Refusal('not_approved', 'This change has no approved approval row and is not applied.', 422);
        }
        $campaign = AdCampaign::query()->findOrFail($change->campaign_id);
        $account = AdAccount::query()->findOrFail($change->ad_account_id);
        $this->ceilings->assertWithin($account, $campaign, $change->kind, $change->proposed['to_daily_budget'] ?? null);
        $connected = ConnectedAccount::query()->findOrFail($account->account_id);
        // M3: claim the change under the row lock, so a second worker finds `applying` and does nothing.
        $change->update(['status' => 'applying', 'rollback' => $this->rollbackFor($change, $campaign)]);

        return ['change' => $change, 'account' => $account, 'campaign' => $campaign, 'connected' => $connected];
    }

    private function send(AdChange $change, AdAccount $account, AdCampaign $campaign, ConnectedAccount $connected, string $actor): AdChange
    {
        $spec = ['kind' => $change->kind] + array_filter(['to_daily_budget' => $change->proposed['to_daily_budget'] ?? null, 'to_status' => $change->proposed['to_status'] ?? null], fn (mixed $v): bool => $v !== null);
        $gateway = $this->gateways->for($account->platform);
        $live = $account->writes_enabled && (bool) config('integrations.ads_writes_live') && $this->mode->forAccount($connected)->live;
        if (! $live) {
            $change->update(['status' => 'test_recorded', 'apply_plan' => $gateway->plan($account, $campaign, $spec), 'last_error' => null]);
            $this->events->record($change, EventType::AdsChangeTestRecorded, 'Test mode: recorded the ad change, nothing was sent', $actor, ['mode' => 'test']);

            return $change;
        }
        // M3: the stop may have been set since prepare(); re-read it right before the platform call and give the change back.
        if ($this->stop->activeFor($change->client_id) !== null) {
            $change->update(['status' => 'approved']);

            throw new Refusal('paused', 'The emergency stop is on; no ad change is applied.', 409);
        }
        try {
            $gateway->apply($account, $campaign, $spec, (string) $connected->accessToken());
        } catch (PlatformRejected|TransportFailure $e) {
            $change->update(['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return $change;
        }
        DB::transaction(function () use ($change, $campaign, $spec): void {
            $change->update(['status' => 'applied', 'applied_at' => CarbonImmutable::now(), 'apply_plan' => null, 'last_error' => null]);
            $campaign->update(array_filter(['daily_budget' => $spec['to_daily_budget'] ?? null, 'status' => $spec['to_status'] ?? null], fn (mixed $v): bool => $v !== null));
            $this->events->record($change, EventType::AdsChangeApplied, 'Ad change applied on the platform', 'system', ['mode' => 'live']);
        });

        return $change;
    }

    /** @return array<string, mixed> what undoes this change */
    private function rollbackFor(AdChange $change, AdCampaign $campaign): array
    {
        return $change->kind === 'budget_change'
            ? ['kind' => 'budget_change', 'to_daily_budget' => $campaign->daily_budget, 'recorded_at' => CarbonImmutable::now()->toIso8601String()]
            : ['kind' => $change->kind === 'pause' ? 'resume' : 'pause', 'recorded_at' => CarbonImmutable::now()->toIso8601String()];
    }
}
