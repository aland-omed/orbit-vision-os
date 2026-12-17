<?php

declare(strict_types=1);

use App\Modules\Ads\Application\ApplyAdChange;
use App\Modules\Ads\Domain\AdAnomalies;
use App\Modules\Ads\Domain\AdMoney;
use App\Modules\Ads\Infrastructure\AdAccount;
use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Ads\Infrastructure\GoogleAdsGateway;
use App\Modules\Ads\Infrastructure\MetaAdsGateway;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Integrations\Application\ResolveMode;
use App\Modules\Policy\Infrastructure\SystemFlag;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../../Support/phase6.php';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['integrations.ads_writes_live' => false]);
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Ads client');
    $this->actingAs($this->owner)->withHeader('Accept', 'application/json');
    $this->base = "/api/v1/clients/{$this->client->id}";
});

function adsPost(string $url, array $data = [], ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? 'ads:'.Str::uuid7())->postJson(test()->base.$url, $data);
}

/** A google_ads ad account (test or live connection) with the fixture campaigns read in. @return array{0: string, 1: array<string, string>} */
function adsAccount(bool $live = false, string $platform = 'google_ads'): array
{
    $t = test();
    $conn = p6Account($t->client, $platform, $live, '1234567890');
    $id = adsPost('/ads/accounts', ['account_id' => $conn->id, 'external_id' => '1234567890', 'name' => 'Main', 'currency' => 'USD'])->assertCreated()->json('data.ad_account.id');
    if (! $live) {
        adsPost("/ads/{$id}/read")->assertOk();
    }
    $campaigns = asOwner(fn () => AdCampaign::query()->where('ad_account_id', $id)->pluck('id', 'name')->all());

    return [$id, $campaigns];
}

function adsCeiling(string $account, string $amount, ?string $campaign = null): void
{
    test()->withHeader('Idempotency-Key', 'bud:'.Str::uuid7())->putJson(test()->base.'/ads/budgets', ['ad_account_id' => $account, 'campaign_id' => $campaign, 'ceiling_amount' => $amount, 'currency' => 'USD'])->assertOk();
}

function adsPolicy(string $max = '25.00'): string
{
    return test()->withHeader('Idempotency-Key', 'pol:'.Str::uuid7())->postJson(test()->base.'/policies', ['action' => 'ad_change', 'ceiling' => ['max_daily_budget' => $max, 'currency' => 'USD']])->assertCreated()->json('data.policy.id');
}

function adsPropose(string $campaign, string $kind, ?string $to = null, ?string $key = null): TestResponse
{
    return adsPost('/ads/changes', ['campaign_id' => $campaign, 'kind' => $kind, 'reason' => 'Performance review'] + ($to === null ? [] : ['to_daily_budget' => $to]), $key);
}

function adsDecide(string $approval, string $decision = 'approve'): void
{
    test()->withHeader('Idempotency-Key', 'dec:'.Str::uuid7())->postJson("/api/v1/approvals/external/{$approval}", ['decision' => $decision])->assertOk();
}

describe('reads', function (): void {
    it('reads recorded fixtures for an account that is not live and labels every campaign', function (): void {
        [$account] = adsAccount();
        $res = $this->getJson($this->base.'/ads')->assertOk();
        expect($res->json('data.campaigns'))->toHaveCount(3)->and(collect($res->json('data.campaigns'))->pluck('source')->unique()->all())->toBe(['recorded_fixture'])
            ->and($res->json('data.notice'))->toContain('recorded sample data')->and($res->json('data.accounts.0.writes_enabled'))->toBeFalse();
        Http::assertNothingSent();
        expect(adsPost("/ads/{$account}/read")->json('data.reason'))->toBe('test_account');
    });

    it('reads a live Google Ads account through searchStream-shaped results and marks the rows live', function (): void {
        [$account] = adsAccount(true);
        Http::fake(['googleads.googleapis.com/*/customers/1234567890/googleAds:search' => Http::response(['results' => [
            ['campaign' => ['id' => '77', 'name' => 'Live search', 'status' => 'ENABLED'], 'campaignBudget' => ['resourceName' => 'customers/1234567890/campaignBudgets/9', 'amountMicros' => '15500000'],
                'metrics' => ['costMicros' => '123450000', 'clicks' => '200', 'impressions' => '3000', 'conversions' => 8]],
        ]])]);
        config(['integrations.apps.google_ads.developer_token' => 'dev-token']);
        $res = adsPost("/ads/{$account}/read")->assertOk();
        expect($res->json('data.source'))->toBe('live');
        $c = asOwner(fn () => AdCampaign::query()->sole());
        expect($c->source)->toBe('live')->and($c->daily_budget)->toBe('15.50')->and($c->status)->toBe('enabled')->and($c->metrics['spend'])->toEqual(123.45);
        Http::assertSent(fn (HttpRequest $r): bool => $r->hasHeader('developer-token', 'dev-token') && $r->hasHeader('Authorization', 'Bearer TOKEN-google_ads'));
    });

    it('parses the recorded Meta Marketing API shapes', function (): void {
        $rows = MetaAdsGateway::parse(
            ['data' => [['id' => '1', 'name' => 'A', 'status' => 'ACTIVE', 'daily_budget' => '2550']]],
            ['data' => [['campaign_id' => '1', 'spend' => '40.5', 'clicks' => '9', 'impressions' => '800', 'actions' => [['action_type' => 'purchase', 'value' => '3'], ['action_type' => 'link_click', 'value' => '9']]]]],
        );
        expect($rows[0]['daily_budget'])->toBe('25.50')->and($rows[0]['metrics']['conversions'])->toBe(3.0)->and($rows[0]['status'])->toBe('active');
        expect(GoogleAdsGateway::parse(['results' => []]))->toBe([])->and(AdMoney::cents('12.5'))->toBe(1250)->and(AdMoney::format(1205))->toBe('12.05');
    });
});

describe('ceilings are enforced in code', function (): void {
    it('refuses a budget increase above the authorized ceiling and writes nothing', function (): void {
        [$account, $campaigns] = adsAccount();
        adsCeiling($account, '30.00');
        adsPolicy('30.00');
        $res = adsPropose($campaigns['Brand - search'], 'budget_change', '31.00')->assertStatus(422);
        expect($res->json('error.code'))->toBe('ceiling_exceeded')->and($res->json('error.details.ceiling'))->toBe('30.00')->and($res->json('error.details.requested'))->toBe('31.00');
        expect(asOwner(fn () => AdChange::query()->count()))->toBe(0)->and(asOwner(fn () => DB::table('external_approvals')->count()))->toBe(0);
        adsPropose($campaigns['Brand - search'], 'budget_change', '30.00')->assertCreated()->assertJsonPath('data.change.status', 'proposed');
    });

    it('uses the lower of the authorized ceiling and the standing policy ceiling', function (): void {
        [$account, $campaigns] = adsAccount();
        adsCeiling($account, '30.00');
        adsPolicy('18.00');
        adsPropose($campaigns['Brand - search'], 'budget_change', '18.01')->assertStatus(422)->assertJsonPath('error.details.ceiling', '18.00');
        adsPropose($campaigns['Brand - search'], 'budget_change', '18.00')->assertCreated();
    });

    it('prefers a campaign ceiling over the account ceiling', function (): void {
        [$account, $campaigns] = adsAccount();
        adsCeiling($account, '30.00');
        adsCeiling($account, '9.00', $campaigns['Brand - search']);
        adsPolicy('30.00');
        adsPropose($campaigns['Brand - search'], 'budget_change', '10.00')->assertStatus(422)->assertJsonPath('error.details.ceiling', '9.00');
        adsPropose($campaigns['Ramadan menu - search'], 'budget_change', '21.00')->assertCreated();
    });

    it('refuses an increase with no standing policy or no authorized ceiling', function (): void {
        [$account, $campaigns] = adsAccount();
        adsPropose($campaigns['Brand - search'], 'budget_change', '9.00')->assertStatus(422)->assertJsonPath('error.code', 'no_policy');
        adsPolicy('50.00');
        adsPropose($campaigns['Brand - search'], 'budget_change', '9.00')->assertStatus(422)->assertJsonPath('error.code', 'no_ceiling');
        adsCeiling($account, '50.00');
        adsPropose($campaigns['Brand - search'], 'budget_change', '9.00')->assertCreated();
    });

    it('lets a decrease and a pause through with only an approval, and refuses a resume that would pass the ceiling', function (): void {
        [$account, $campaigns] = adsAccount();
        adsPropose($campaigns['Brand - search'], 'budget_change', '4.00')->assertCreated();
        adsPropose($campaigns['Brand - search'], 'pause')->assertCreated();
        adsPropose($campaigns['Delivery - display'], 'pause')->assertStatus(422)->assertJsonPath('error.code', 'no_change');
        adsPropose($campaigns['Delivery - display'], 'resume')->assertStatus(422)->assertJsonPath('error.code', 'no_policy');
        adsPolicy('50.00');
        adsCeiling($account, '10.00');
        adsPropose($campaigns['Delivery - display'], 'resume')->assertStatus(422)->assertJsonPath('error.code', 'ceiling_exceeded');
        adsCeiling($account, '12.00');
        adsPropose($campaigns['Delivery - display'], 'resume')->assertCreated();
    });

    it('is not fooled by a policy in another currency or another client', function (): void {
        [$account, $campaigns] = adsAccount();
        adsCeiling($account, '30.00');
        $this->withHeader('Idempotency-Key', 'pol:eur-key')->postJson($this->base.'/policies', ['action' => 'ad_change', 'ceiling' => ['max_daily_budget' => '30.00', 'currency' => 'EUR']])->assertCreated();
        adsPropose($campaigns['Brand - search'], 'budget_change', '9.00')->assertStatus(422)->assertJsonPath('error.code', 'no_policy');
    });

    it('requires approve-publish-ads to set a ceiling', function (): void {
        [$account] = adsAccount();
        $editor = asOwner(fn () => User::factory()->role(Role::Editor)->create());
        $this->actingAs($editor)->withHeader('Idempotency-Key', 'bud:editor-key')->putJson($this->base.'/ads/budgets', ['ad_account_id' => $account, 'campaign_id' => null, 'ceiling_amount' => '5.00', 'currency' => 'USD'])->assertStatus(404);
    });

    it('proposing the same thing with the same key returns the same change', function (): void {
        [, $campaigns] = adsAccount();
        $a = adsPropose($campaigns['Brand - search'], 'pause', null, 'ads:same-key-1')->assertCreated()->json('data.change.id');
        $b = adsPropose($campaigns['Brand - search'], 'pause', null, 'ads:same-key-1')->json('data.change.id');
        expect($b)->toBe($a)->and(asOwner(fn () => AdChange::query()->count()))->toBe(1);
    });
});

describe('apply', function (): void {
    it('never applies a change without an approved approval row', function (): void {
        [, $campaigns] = adsAccount();
        $id = adsPropose($campaigns['Brand - search'], 'pause')->assertCreated()->json('data.change.id');
        adsPost("/ads/changes/{$id}/apply", [], 'apply-key-1')->assertStatus(422)->assertJsonPath('error.code', 'not_approved');
        expect(asOwner(fn () => AdChange::query()->findOrFail($id))->status)->toBe('proposed');
        $approval = asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id;
        adsDecide($approval, 'reject');
        adsPost("/ads/changes/{$id}/apply", [], 'apply-key-2')->assertStatus(422);
        expect(asOwner(fn () => AdChange::query()->findOrFail($id))->status)->toBe('rejected');
        Http::assertNothingSent();
    });

    it('records an approved change in test mode with its plan and rollback, and never calls it applied', function (): void {
        [$account, $campaigns] = adsAccount();
        adsCeiling($account, '30.00');
        adsPolicy('30.00');
        $id = adsPropose($campaigns['Brand - search'], 'budget_change', '14.00')->assertCreated()->json('data.change.id');
        adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id);
        $res = adsPost("/ads/changes/{$id}/apply", [], 'apply-key-3')->assertOk();
        expect($res->json('data.change.status'))->toBe('test_recorded')->and($res->json('data.change.mode'))->toBe('test')->and($res->json('data.change.applied_at'))->toBeNull()
            ->and($res->json('data.change.rollback.to_daily_budget'))->toBe('8.00')->and($res->json('data.change.apply_plan.0.step'))->toBe('update_campaign_budget')
            ->and($res->json('data.change.apply_plan.0.body.operations.0.update.amountMicros'))->toBe('14000000');
        expect(asOwner(fn () => AdCampaign::query()->findOrFail($campaigns['Brand - search']))->daily_budget)->toBe('8.00');
        expect(asOwner(fn () => DB::table('events')->where('type', 'ads.change_test_recorded')->count()))->toBe(1)->and(asOwner(fn () => DB::table('events')->where('type', 'ads.change_applied')->count()))->toBe(0);
        Http::assertNothingSent();
        // Replay returns the same row and nothing else happens.
        adsPost("/ads/changes/{$id}/apply", [], 'apply-key-3')->assertOk();
        // A test-recorded change was never applied, so there is nothing to roll back.
        adsPost("/ads/changes/{$id}/rollback", [], 'rollback-key-0')->assertStatus(422)->assertJsonPath('error.code', 'not_applied');
    });

    it('checks the ceiling again at apply time', function (): void {
        [$account, $campaigns] = adsAccount();
        adsCeiling($account, '30.00');
        $policy = adsPolicy('30.00');
        $id = adsPropose($campaigns['Brand - search'], 'budget_change', '20.00')->assertCreated()->json('data.change.id');
        adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id);
        adsCeiling($account, '15.00');
        adsPost("/ads/changes/{$id}/apply", [], 'apply-key-4')->assertStatus(422)->assertJsonPath('error.code', 'ceiling_exceeded');
        adsCeiling($account, '30.00');
        $this->postJson("/api/v1/policies/{$policy}/deactivate")->assertOk();
        adsPost("/ads/changes/{$id}/apply", [], 'apply-key-5')->assertStatus(422)->assertJsonPath('error.code', 'no_policy');
        expect(asOwner(fn () => AdChange::query()->findOrFail($id))->status)->toBe('approved');
    });

    it('refuses to apply while the emergency stop is on', function (): void {
        [, $campaigns] = adsAccount();
        $id = adsPropose($campaigns['Brand - search'], 'pause')->assertCreated()->json('data.change.id');
        adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id);
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));
        adsPost("/ads/changes/{$id}/apply", [], 'apply-key-6')->assertStatus(409)->assertJsonPath('error.code', 'paused');
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => false]]));
        asOwner(fn () => DB::table('clients')->where('id', $this->client->id)->update(['ai_paused_at' => now()]));
        adsPost("/ads/changes/{$id}/apply", [], 'apply-key-7')->assertStatus(409);
        Http::assertNothingSent();
    });

    it('writes to the platform only when the account is live for writes, keeps a rollback record and can propose the undo', function (): void {
        [$account] = adsAccount(true);
        Http::fake([
            'googleads.googleapis.com/*/googleAds:search' => Http::response(['results' => [['campaign' => ['id' => '77', 'name' => 'Live', 'status' => 'ENABLED'], 'campaignBudget' => ['resourceName' => 'customers/1234567890/campaignBudgets/9', 'amountMicros' => '15000000'], 'metrics' => []]]]),
            'googleads.googleapis.com/*/campaignBudgets:mutate' => Http::response(['results' => [['resourceName' => 'customers/1234567890/campaignBudgets/9']]]),
        ]);
        adsPost("/ads/{$account}/read")->assertOk();
        $campaign = asOwner(fn () => AdCampaign::query()->sole())->id;
        adsCeiling($account, '30.00');
        adsPolicy('30.00');
        $id = adsPropose($campaign, 'budget_change', '20.00')->assertCreated()->json('data.change.id');
        adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id);
        // Writes not enabled yet: still test mode, even for a live connection.
        expect(adsPost("/ads/changes/{$id}/apply", [], 'apply-key-8')->json('data.change.status'))->toBe('test_recorded');
        // A second approved change, with writes enabled by the account and the environment.
        asOwner(fn () => AdAccount::query()->whereKey($account)->update(['writes_enabled' => true]));
        config(['integrations.ads_writes_live' => true]);
        $id2 = adsPropose($campaign, 'budget_change', '22.00', 'ads:second')->assertCreated()->json('data.change.id');
        adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id2))->approval_id);
        $res = adsPost("/ads/changes/{$id2}/apply", [], 'apply-key-9')->assertOk();
        expect($res->json('data.change.status'))->toBe('applied')->and($res->json('data.change.mode'))->toBe('live')->and($res->json('data.change.applied_at'))->not->toBeNull()
            ->and($res->json('data.change.rollback.to_daily_budget'))->toBe('15.00');
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), 'campaignBudgets:mutate') && $r['operations'][0]['update']['amountMicros'] === '22000000' && $r['operations'][0]['updateMask'] === 'amount_micros');
        expect(asOwner(fn () => AdCampaign::query()->findOrFail($campaign))->daily_budget)->toBe('22.00');
        // The undo is a new proposal that goes through the same gate.
        $undo = adsPost("/ads/changes/{$id2}/rollback", [], 'rollback-key-1')->assertCreated();
        expect($undo->json('data.change.status'))->toBe('proposed')->and($undo->json('data.change.rolls_back_id'))->toBe($id2)->and($undo->json('data.change.proposed.to_daily_budget'))->toBe('15.00');
    });

    it('records a platform failure and leaves the campaign untouched', function (): void {
        [$account] = adsAccount(true);
        Http::fake([
            'googleads.googleapis.com/*/googleAds:search' => Http::response(['results' => [['campaign' => ['id' => '77', 'name' => 'Live', 'status' => 'ENABLED'], 'campaignBudget' => ['resourceName' => 'customers/1234567890/campaignBudgets/9', 'amountMicros' => '15000000'], 'metrics' => []]]]),
            'googleads.googleapis.com/*/campaigns:mutate' => Http::response(['error' => ['message' => 'USER_PERMISSION_DENIED']], 403),
        ]);
        adsPost("/ads/{$account}/read")->assertOk();
        asOwner(fn () => AdAccount::query()->whereKey($account)->update(['writes_enabled' => true]));
        config(['integrations.ads_writes_live' => true]);
        $campaign = asOwner(fn () => AdCampaign::query()->sole())->id;
        $id = adsPropose($campaign, 'pause')->assertCreated()->json('data.change.id');
        adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id);
        $res = adsPost("/ads/changes/{$id}/apply", [], 'apply-key-10')->assertOk();
        expect($res->json('data.change.status'))->toBe('failed')->and($res->json('data.change.last_error'))->toContain('USER_PERMISSION_DENIED')
            ->and(asOwner(fn () => AdCampaign::query()->findOrFail($campaign))->status)->toBe('enabled');
    });
});

describe('anomalies by code', function (): void {
    it('flags spend without conversions and a cost-per-conversion spike, and nothing with too few campaigns', function (): void {
        $c = fn (string $id, string $status, float $spend, float $conv): array => ['id' => $id, 'name' => $id, 'status' => $status, 'metrics' => ['spend' => $spend, 'conversions' => $conv]];
        $flags = AdAnomalies::flags([$c('a', 'enabled', 100, 10), $c('b', 'enabled', 110, 10), $c('c', 'enabled', 105, 10), $c('d', 'enabled', 400, 5), $c('e', 'enabled', 80, 0), $c('f', 'paused', 90, 0), $c('g', 'enabled', 10, 0)]);
        expect(collect($flags)->map(fn (array $f): string => $f['campaign_id'].':'.$f['flag'])->sort()->values()->all())->toBe(['d:cpa_spike', 'e:spend_without_conversions']);
        expect(AdAnomalies::flags([$c('a', 'enabled', 100, 10), $c('d', 'enabled', 900, 5)]))->toBe([]);
    });

    it('serves the anomalies with the page read', function (): void {
        adsAccount();
        $res = $this->getJson($this->base.'/ads')->assertOk();
        expect($res->json('data.anomalies'))->toBe([]);
    });
});

it('claims a change as applying under the lock: a second apply sends nothing, and a stop set before the platform call gives the change back (p8.security M3)', function (): void {
    [$account] = adsAccount(true);
    Http::fake([
        'googleads.googleapis.com/*/googleAds:search' => Http::response(['results' => [['campaign' => ['id' => '77', 'name' => 'Live', 'status' => 'ENABLED'], 'campaignBudget' => ['resourceName' => 'customers/1234567890/campaignBudgets/9', 'amountMicros' => '15000000'], 'metrics' => []]]]),
        'googleads.googleapis.com/*/campaignBudgets:mutate' => function () {
            // A second worker arrives while the first is mid-call: the row is `applying`, so it must send nothing.
            $again = app(ApplyAdChange::class)->handle(test()->client->id, test()->changeId, 'worker-2');
            expect($again->status)->toBe('applying');

            return Http::response(['results' => [['resourceName' => 'customers/1234567890/campaignBudgets/9']]]);
        },
    ]);
    adsPost("/ads/{$account}/read")->assertOk();
    $campaign = asOwner(fn () => AdCampaign::query()->sole())->id;
    adsCeiling($account, '30.00');
    adsPolicy('30.00');
    asOwner(fn () => AdAccount::query()->whereKey($account)->update(['writes_enabled' => true]));
    config(['integrations.ads_writes_live' => true]);
    $id = adsPropose($campaign, 'budget_change', '22.00')->assertCreated()->json('data.change.id');
    $this->changeId = $id;
    adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id);
    adsPost("/ads/changes/{$id}/apply", [], 'apply-conc-1')->assertOk();
    $sent = collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), 'campaignBudgets:mutate'))->count();
    expect($sent)->toBe(1)->and(asOwner(fn () => AdChange::query()->findOrFail($id))->status)->toBe('applied');
});

it('re-reads the emergency stop right before the platform call and returns the change to approved (p8.security M3)', function (): void {
    [$account] = adsAccount(true);
    Http::fake(['googleads.googleapis.com/*/googleAds:search' => Http::response(['results' => [['campaign' => ['id' => '77', 'name' => 'Live', 'status' => 'ENABLED'], 'campaignBudget' => ['resourceName' => 'customers/1234567890/campaignBudgets/9', 'amountMicros' => '15000000'], 'metrics' => []]]])]);
    adsPost("/ads/{$account}/read")->assertOk();
    $campaign = asOwner(fn () => AdCampaign::query()->sole())->id;
    adsCeiling($account, '30.00');
    adsPolicy('30.00');
    asOwner(fn () => AdAccount::query()->whereKey($account)->update(['writes_enabled' => true]));
    config(['integrations.ads_writes_live' => true]);
    $id = adsPropose($campaign, 'budget_change', '22.00')->assertCreated()->json('data.change.id');
    adsDecide(asOwner(fn () => AdChange::query()->findOrFail($id))->approval_id);
    // The gateway is reached through ResolveMode inside send(); flip the stop as the mode is resolved.
    app()->extend(ResolveMode::class, function ($mode) {
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));

        return $mode;
    });
    adsPost("/ads/changes/{$id}/apply", [], 'apply-conc-2')->assertStatus(409)->assertJsonPath('error.code', 'paused');
    expect(asOwner(fn () => AdChange::query()->findOrFail($id))->status)->toBe('approved');
    expect(collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), 'campaignBudgets:mutate'))->count())->toBe(0);
});
