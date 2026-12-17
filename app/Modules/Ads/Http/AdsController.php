<?php

declare(strict_types=1);

namespace App\Modules\Ads\Http;

use App\Modules\Ads\Application\AdsView;
use App\Modules\Ads\Application\ApplyAdChange;
use App\Modules\Ads\Application\ProposeAdChange;
use App\Modules\Ads\Application\ReadAdAccount;
use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdBudget;
use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Shared\Domain\Refusal;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Owner-only ads reads, proposals and gated applies (docs/API-CONTRACTS.md, "Phase 6"). */
final readonly class AdsController
{
    public function __construct(private ClientWrites $http, private AdsView $view, private ReadAdAccount $read, private ProposeAdChange $propose, private ApplyAdChange $apply) {}

    public function index(string $client): JsonResponse
    {
        $this->http->authorize($client);

        return ApiResponse::ok($this->view->handle(strtolower($client)));
    }

    public function createAccount(Request $request, string $client): JsonResponse
    {
        $this->http->authorize($client, true);
        $data = $request->validate([
            'account_id' => ['required', 'uuid'], 'external_id' => ['required', 'string', 'max:64'], 'name' => ['required', 'string', 'max:200'],
            'currency' => ['required', 'regex:/^[A-Z]{3}$/'], 'access_tier' => ['sometimes', Rule::in(['read_only', 'explorer', 'basic', 'standard'])],
        ]);
        $client = strtolower($client);

        return $this->http->write($request, $client, 'ads:account', $data, function () use ($client, $data): array {
            $connected = ConnectedAccount::query()->where('client_id', $client)->find(strtolower($data['account_id']));
            if (! $connected instanceof ConnectedAccount || ! $connected->platformEnum()->isAds()) {
                throw new Refusal('account_not_found', 'Connect a Google Ads or Meta Marketing API account for this client first.', 422);
            }
            $a = AdAccount::query()->create(['client_id' => $client, 'account_id' => $connected->id, 'platform' => $connected->platform, 'external_id' => $data['external_id'],
                'name' => $data['name'], 'currency' => $data['currency'], 'access_tier' => $data['access_tier'] ?? 'read_only', 'writes_enabled' => false]);

            return ['ad_account' => ['id' => $a->id, 'platform' => $a->platform, 'name' => $a->name, 'currency' => $a->currency, 'writes_enabled' => $a->writes_enabled]];
        });
    }

    public function readAccount(Request $request, string $client, string $account): JsonResponse
    {
        $this->http->authorize($client, true);
        $row = AdAccount::query()->where('client_id', strtolower($client))->find(strtolower($account));
        if (! $row instanceof AdAccount) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }

        return ApiResponse::ok($this->read->handle($row));
    }

    public function setBudget(Request $request, string $client): JsonResponse
    {
        $this->http->authorize($client, true, ['approve-publish-ads']);
        $data = $request->validate([
            'ad_account_id' => ['required', 'uuid'], 'campaign_id' => ['present', 'nullable', 'uuid'],
            'ceiling_amount' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/'], 'currency' => ['required', 'regex:/^[A-Z]{3}$/'],
        ]);
        $client = strtolower($client);
        $user = (string) $request->user()?->getAuthIdentifier();

        return $this->http->write($request, $client, 'ads:budget', $data, function () use ($client, $data, $user): array {
            $account = AdAccount::query()->where('client_id', $client)->find(strtolower($data['ad_account_id']));
            if (! $account instanceof AdAccount || $account->currency !== $data['currency']) {
                throw new Refusal('account_not_found', 'That ad account does not exist for this client in that currency.', 422);
            }
            $campaign = isset($data['campaign_id']) ? strtolower($data['campaign_id']) : null;
            $budget = AdBudget::query()->where('ad_account_id', $account->id)->when($campaign === null, fn ($q) => $q->whereNull('campaign_id'), fn ($q) => $q->where('campaign_id', $campaign))->first()
                ?? new AdBudget(['client_id' => $client, 'ad_account_id' => $account->id, 'campaign_id' => $campaign]);
            $budget->fill(['ceiling_amount' => $data['ceiling_amount'], 'currency' => $data['currency'], 'set_by' => $user])->save();

            return ['budget' => ['ad_account_id' => $account->id, 'campaign_id' => $campaign, 'ceiling_amount' => $budget->ceiling_amount, 'currency' => $budget->currency]];
        }, 200);
    }

    public function proposeChange(Request $request, string $client): JsonResponse
    {
        $this->http->authorize($client, true);
        $data = $request->validate([
            'campaign_id' => ['required', 'uuid'], 'kind' => ['required', Rule::in(['budget_change', 'pause', 'resume'])],
            'to_daily_budget' => ['required_if:kind,budget_change', 'nullable', 'string', 'max:14'], 'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $client = strtolower($client);
        $user = (string) $request->user()?->getAuthIdentifier();
        $key = (string) $request->header('Idempotency-Key');

        return $this->http->write($request, $client, 'ads:propose', $data, fn (): array => ['change' => $this->present($this->propose->handle(
            $client, "user:{$user}", strtolower($data['campaign_id']), $data['kind'], $data['to_daily_budget'] ?? null, $data['reason'], $key,
        ))]);
    }

    public function applyChange(Request $request, string $client, string $change): JsonResponse
    {
        $this->http->authorize($client, true, ['approve-publish-ads']);
        $user = (string) $request->user()?->getAuthIdentifier();
        $client = strtolower($client);

        return $this->http->write($request, $client, 'ads:apply:'.strtolower($change), [], fn (): array => ['change' => $this->present($this->apply->handle($client, strtolower($change), "user:{$user}"))], 200);
    }

    public function rollbackChange(Request $request, string $client, string $change): JsonResponse
    {
        $this->http->authorize($client, true);
        $user = (string) $request->user()?->getAuthIdentifier();
        $client = strtolower($client);
        $key = (string) $request->header('Idempotency-Key');

        return $this->http->write($request, $client, 'ads:rollback:'.strtolower($change), [], function () use ($client, $change, $user, $key): array {
            $original = AdChange::query()->where('client_id', $client)->find(strtolower($change));
            if (! $original instanceof AdChange) {
                throw new Refusal('not_found', 'Not found.', 404);
            }
            if ($original->status !== 'applied' || $original->rollback === null) {
                throw new Refusal('not_applied', 'Only a change that was really applied, with a rollback record, can be rolled back.', 422);
            }

            return ['change' => $this->present($this->propose->handle(
                $client, "user:{$user}", $original->campaign_id, (string) $original->rollback['kind'], $original->rollback['to_daily_budget'] ?? null,
                'Roll back change '.$original->id, $key, $original->id,
            ))];
        });
    }

    /** @return array<string, mixed> */
    private function present(AdChange $c): array
    {
        return ['id' => $c->id, 'campaign_id' => $c->campaign_id, 'kind' => $c->kind, 'proposed' => $c->proposed, 'status' => $c->status, 'approval_id' => $c->approval_id,
            'rolls_back_id' => $c->rolls_back_id, 'applied_at' => $c->applied_at?->toIso8601String(), 'rollback' => $c->rollback, 'apply_plan' => $c->apply_plan, 'last_error' => $c->last_error,
            'mode' => $c->status === 'test_recorded' ? 'test' : ($c->status === 'applied' ? 'live' : null)];
    }
}
