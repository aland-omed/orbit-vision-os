<?php

declare(strict_types=1);

use App\Modules\Ads\Infrastructure\AdCampaign;
use App\Modules\Ads\Infrastructure\AdChange;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Policy\Infrastructure\SystemFlag;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Workflows\Application\StartWorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/phase6.php';

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    $this->agent = fakeAgent();
    rvLoad();
    config(['integrations.ads_writes_live' => false]);
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    $this->client = makeClient('Agent endpoints client');
    $this->other = makeClient('Other client');
});

/** @return array{0: string, 1: object} a running step of the workflow and its capability JWT */
function p6Start(string $workflow, string $step, array $trigger, ?object $client = null): array
{
    $t = test();
    $run = app(StartWorkflowRun::class)->handle($workflow, $client ?? $t->client, $trigger, 'p6gap-'.Str::uuid7(), 'system');
    // Earlier steps of the workflow count as done (their own tests live with the engine), so the step under test is ready.
    $earlier = ['propose' => ['read', 'recommend'], 'snapshot' => []][$step] ?? [];
    foreach ($earlier as $key) {
        asOwner(fn () => DB::table('run_steps')->where('run_id', $run->id)->where('key', $key)->update(['status' => 'completed', 'finished_at' => now()]));
    }
    rvTick();
    $row = rvStep($run, $step);

    return [rvJwt($t, $row), $row];
}

function p6PublishBody(object $t, ?string $artifact = null, ?string $account = null): array
{
    return [
        'artifact_id' => $artifact ?? p6Artifact($t->client, $t->owner, 'agent-'.Str::random(8)),
        'account_id' => $account ?? p6Account($t->client, 'instagram')->id,
        'format' => 'image', 'caption' => 'Fresh bread every morning', 'media' => [['url' => 'https://cdn.example/a.jpg', 'kind' => 'image']],
        'scheduled_for' => CarbonImmutable::now()->addHours(3)->toIso8601String(),
    ];
}

describe('publish_schedule', function (): void {
    it('opens an approval for the owner and never reports a test-mode publication as published', function (): void {
        [$jwt, $step] = p6Start('publish', 'schedule', ['kind' => 'publish']);
        $res = rvCall('POST', '/internal/v1/publications/schedule', $jwt, p6PublishBody($this), 'agent-pub-0001')->assertCreated();
        expect($res->json('data.status'))->toBe('requires_approval')
            ->and($res->json('data.publication.status'))->toBe('pending_approval')
            ->and($res->json('data.publication.mode'))->toBe('test')
            ->and($res->json('data.note'))->toContain('test mode')->and($res->json('data.note'))->not->toContain('published');
        $row = asOwner(fn () => Publication::query()->sole());
        $approval = asOwner(fn () => ExternalApproval::query()->sole());
        expect($row->created_by)->toBe('role:producer')->and($row->step_id)->toBe($step->id)->and($row->run_id)->toBe($step->run_id)
            ->and($approval->status)->toBe('pending')->and($approval->requested_by)->toBeNull()->and($approval->kind)->toBe('publish');
        Http::assertNothingSent();
    });

    it('is idempotent: the same key returns the first answer, a different body with that key conflicts', function (): void {
        [$jwt] = p6Start('publish', 'schedule', ['kind' => 'publish']);
        $body = p6PublishBody($this);
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, $body, 'agent-pub-0002')->assertCreated();
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, $body, 'agent-pub-0002')->assertOk();
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, ['caption' => 'Other'] + $body, 'agent-pub-0002')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        expect(asOwner(fn () => Publication::query()->count()))->toBe(1)->and(asOwner(fn () => ExternalApproval::query()->count()))->toBe(1);
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, $body)->assertStatus(422);
    });

    it('answers scheduled only when a standing policy covers it, and still never approves by itself', function (): void {
        $owner = $this->owner;
        $this->actingAs($owner)->withHeader('Accept', 'application/json')
            ->withHeader('Idempotency-Key', 'pol:'.Str::uuid7())->postJson("/api/v1/clients/{$this->client->id}/policies", ['action' => 'publish', 'ceiling' => ['platforms' => ['instagram'], 'max_per_day' => 2]])->assertCreated();
        [$jwt] = p6Start('publish', 'schedule', ['kind' => 'publish']);
        $res = rvCall('POST', '/internal/v1/publications/schedule', $jwt, p6PublishBody($this), 'agent-pub-0003')->assertCreated();
        expect($res->json('data.status'))->toBe('scheduled')->and($res->json('data.publication.policy_id'))->not->toBeNull()->and($res->json('data.publication.approval_id'))->toBeNull()
            ->and($res->json('data.publication.status'))->toBe('scheduled');
    });

    it('refuses an unapproved artifact, another client\'s artifact, a wrong role and a paused agency', function (): void {
        [$jwt] = p6Start('publish', 'schedule', ['kind' => 'publish']);
        $draft = p6Artifact($this->client, $this->owner, 'agent-draft', 'graphic', 'draft');
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, p6PublishBody($this, $draft), 'agent-pub-0004')->assertStatus(422)->assertJsonPath('error.code', 'artifact_not_approved');
        $foreign = p6Artifact($this->other, $this->owner, 'agent-foreign');
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, p6PublishBody($this, $foreign), 'agent-pub-0005')->assertStatus(422)->assertJsonPath('error.code', 'artifact_not_approved');
        $foreignAccount = p6Account($this->other, 'instagram')->id;
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, p6PublishBody($this, null, $foreignAccount), 'agent-pub-0006')->assertStatus(422)->assertJsonPath('error.code', 'account_not_found');
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, ['unknown' => 1] + p6PublishBody($this), 'agent-pub-0007')->assertStatus(422);
        expect(asOwner(fn () => Publication::query()->count()))->toBe(0);

        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));
        rvCall('POST', '/internal/v1/publications/schedule', $jwt, p6PublishBody($this), 'agent-pub-0008')->assertStatus(409)->assertJsonPath('error.code', 'paused');
    });

    it('is closed to every other role, and to a token without the scope', function (): void {
        [$ads] = p6Start('ads_review', 'read', ['kind' => 'ads_review']);
        rvCall('POST', '/internal/v1/publications/schedule', $ads, p6PublishBody($this), 'agent-pub-0009')->assertStatus(403);
        rvCall('POST', '/internal/v1/publications/schedule', 'not-a-token', p6PublishBody($this), 'agent-pub-0010')->assertStatus(401);
        expect(asOwner(fn () => Publication::query()->count()))->toBe(0);
    });
});

describe('ads_read and ads_propose_change', function (): void {
    function p6AdsSetup(object $t): array
    {
        $conn = p6Account($t->client, 'google_ads', false, '1234567890');
        $owner = $t->actingAs($t->owner)->withHeader('Accept', 'application/json');
        $id = $owner->withHeader('Idempotency-Key', 'acc:'.Str::uuid7())->postJson("/api/v1/clients/{$t->client->id}/ads/accounts", ['account_id' => $conn->id, 'external_id' => '1234567890', 'name' => 'Main', 'currency' => 'USD'])->json('data.ad_account.id');
        $owner->withHeader('Idempotency-Key', 'read:'.Str::uuid7())->postJson("/api/v1/clients/{$t->client->id}/ads/{$id}/read")->assertOk();
        $campaigns = asOwner(fn () => AdCampaign::query()->where('ad_account_id', $id)->orderBy('name')->get());
        $t->flushSession();

        return [$id, $campaigns];
    }

    it('reads campaigns labelled as recorded fixtures and hides connection details', function (): void {
        p6AdsSetup($this);
        [$jwt] = p6Start('ads_review', 'read', ['kind' => 'ads_review']);
        $res = rvCall('GET', '/internal/v1/ads', $jwt)->assertOk();
        expect($res->json('data.campaigns'))->toHaveCount(3)->and(collect($res->json('data.campaigns'))->pluck('source')->unique()->all())->toBe(['recorded_fixture'])
            ->and($res->json('data.notice'))->toContain('recorded sample data')
            ->and(array_keys($res->json('data.accounts.0')))->not->toContain('connected_account_id')->and(array_keys($res->json('data.accounts.0')))->not->toContain('external_id');
    });

    it('does not show another client\'s campaigns', function (): void {
        p6AdsSetup($this);
        [$jwt] = p6Start('ads_review', 'read', ['kind' => 'ads_review'], $this->other);
        expect(rvCall('GET', '/internal/v1/ads', $jwt)->assertOk()->json('data.campaigns'))->toBe([]);
    });

    it('proposes a change only within the ceiling and opens an approval; it never applies', function (): void {
        [$account, $campaigns] = p6AdsSetup($this);
        $campaign = $campaigns->first();
        $this->actingAs($this->owner)->withHeader('Accept', 'application/json')->withHeader('Idempotency-Key', 'bud:'.Str::uuid7())
            ->putJson("/api/v1/clients/{$this->client->id}/ads/budgets", ['ad_account_id' => $account, 'campaign_id' => null, 'ceiling_amount' => '50.00', 'currency' => 'USD'])->assertOk();
        $this->withHeader('Idempotency-Key', 'pol:'.Str::uuid7())->postJson("/api/v1/clients/{$this->client->id}/policies", ['action' => 'ad_change', 'ceiling' => ['max_daily_budget' => '40.00', 'currency' => 'USD']])->assertCreated();
        [$jwt, $step] = p6Start('ads_review', 'propose', ['kind' => 'ads_review']);
        $to = (string) number_format(((float) $campaign->daily_budget) + 1, 2, '.', '');

        $res = rvCall('POST', '/internal/v1/ads/changes', $jwt, ['campaign_id' => $campaign->id, 'kind' => 'budget_change', 'to_daily_budget' => $to, 'reason' => 'Strong conversion rate this week'], 'agent-ad-0001')->assertCreated();
        expect($res->json('data.status'))->toBe('requires_approval')->and($res->json('data.change.status'))->toBe('proposed')->and($res->json('data.note'))->toContain('nothing was sent');
        $change = asOwner(fn () => AdChange::query()->sole());
        $approval = asOwner(fn () => ExternalApproval::query()->sole());
        expect($change->proposed_by)->toBe('role:ads_analyst')->and($change->step_id)->toBe($step->id)->and($change->applied_at)->toBeNull()
            ->and($approval->status)->toBe('pending')->and($approval->kind)->toBe('ad_change');
        rvCall('POST', '/internal/v1/ads/changes', $jwt, ['campaign_id' => $campaign->id, 'kind' => 'budget_change', 'to_daily_budget' => $to, 'reason' => 'Strong conversion rate this week'], 'agent-ad-0001')->assertOk();
        expect(asOwner(fn () => AdChange::query()->count()))->toBe(1);

        $over = rvCall('POST', '/internal/v1/ads/changes', $jwt, ['campaign_id' => $campaign->id, 'kind' => 'budget_change', 'to_daily_budget' => '900.00', 'reason' => 'Try a huge increase'], 'agent-ad-0002')->assertStatus(422);
        expect($over->json('error.code'))->toBeIn(['ceiling_exceeded', 'no_policy', 'no_ceiling'])->and(asOwner(fn () => AdChange::query()->count()))->toBe(1);
        Http::assertNothingSent();
    });

    it('refuses a campaign of another client, a paused agency, and a producer token', function (): void {
        [, $campaigns] = p6AdsSetup($this);
        [$jwt] = p6Start('ads_review', 'propose', ['kind' => 'ads_review'], $this->other);
        rvCall('POST', '/internal/v1/ads/changes', $jwt, ['campaign_id' => $campaigns->first()->id, 'kind' => 'pause', 'reason' => 'Not mine to touch'], 'agent-ad-0003')->assertStatus(404);
        [$mine] = p6Start('ads_review', 'propose', ['kind' => 'ads_review']);
        asOwner(fn () => SystemFlag::query()->updateOrCreate(['key' => 'ai_paused'], ['value' => ['paused' => true]]));
        rvCall('POST', '/internal/v1/ads/changes', $mine, ['campaign_id' => $campaigns->first()->id, 'kind' => 'pause', 'reason' => 'Paused agency'], 'agent-ad-0004')->assertStatus(409)->assertJsonPath('error.code', 'paused');
        asOwner(fn () => SystemFlag::query()->where('key', 'ai_paused')->delete());
        [$producer] = p6Start('publish', 'schedule', ['kind' => 'publish']);
        rvCall('POST', '/internal/v1/ads/changes', $producer, ['campaign_id' => $campaigns->first()->id, 'kind' => 'pause', 'reason' => 'Wrong role'], 'agent-ad-0005')->assertStatus(403);
        expect(asOwner(fn () => AdChange::query()->count()))->toBe(0);
    });
});

describe('report_read', function (): void {
    it('returns the deterministic snapshot of a month with its data sources and submits nothing', function (): void {
        [$jwt] = p6Start('monthly_report', 'snapshot', ['kind' => 'monthly_report', 'month' => '2026-10']);
        $res = rvCall('GET', '/internal/v1/reports/2026-10', $jwt)->assertOk();
        expect($res->json('data.report.month'))->toBe('2026-10')->and($res->json('data.report.status'))->toBe('draft')
            ->and($res->json('data.report.data_sources'))->toBeArray()->and($res->json('data.report.note'))->toContain('recorded_fixture');
        rvCall('GET', '/internal/v1/reports/2026-13', $jwt)->assertStatus(404);
        expect(asOwner(fn () => ExternalApproval::query()->count()))->toBe(0);
    });

    it('is closed to the producer role', function (): void {
        [$jwt] = p6Start('publish', 'schedule', ['kind' => 'publish']);
        rvCall('GET', '/internal/v1/reports/2026-10', $jwt)->assertStatus(403);
    });
});
