<?php

declare(strict_types=1);

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Roles\Application\LoadRolePrompts;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Testing\TestResponse;

/*
 * Shared helpers for the p1.roles_v0 tests (Roles, Knowledge, Research, Artifacts): a W2 run driven
 * by the dispatcher with a FakeAgentService, the step's own capability JWT, and the agent service's
 * completion report. Required once by each of those test files.
 */

function rvLoad(bool $roles = true): void
{
    asOwner(function () use ($roles): void {
        app(LoadWorkflowDefinitions::class)->handle();
        if ($roles) {
            app(LoadRolePrompts::class)->handle();
        }
    });
}

function rvRun(Client $client, string $key = 'rv-run-1'): WorkflowRun
{
    return app(StartWorkflowRun::class)->handle('occasion_brief', $client, ['kind' => 'director', 'window' => ['from' => '2027-03-01', 'to' => '2027-05-31']], $key, 'system');
}

/** @return array<string, mixed> */
function rvTick(): array
{
    return app(StartReadySteps::class)->handle();
}

function rvStep(WorkflowRun $run, string $key): RunStep
{
    return asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', $key)->orderByDesc('attempt')->firstOrFail());
}

/** The capability JWT the dispatcher sent with the step's latest start. */
function rvJwt(object $t, RunStep $step): string
{
    return $t->agent->startFor($step->id)->capabilityToken;
}

function rvCall(string $method, string $uri, string $jwt, array $body = [], ?string $key = null): TestResponse
{
    $headers = ['Authorization' => "Bearer {$jwt}"] + ($key === null ? [] : ['Idempotency-Key' => $key]);

    return test()->flushHeaders()->json($method, $uri, $body, $headers);
}

/**
 * @param  array<string, mixed>  $output
 * @param  list<array{kind: string, id: string}>  $evidence
 * @return array<string, mixed>
 */
function rvEnvelope(array $output, array $evidence = [], string $summary = 'Summary for the next role.'): array
{
    return ['summary_for_next_role' => $summary, 'output' => $output, 'evidence' => $evidence, 'confidence' => 'medium', 'open_questions' => [], 'requests' => []];
}

/** @return array<string, mixed> a W2 v2 discover output */
function rvDiscover(?string $memoId = null, ?string $sourceId = null): array
{
    return [
        'window' => ['from' => '2027-03-01', 'to' => '2027-05-31'],
        'occasions' => [[
            'name' => 'Fixture occasion', 'occasion_id' => null, 'date' => '2027-03-21', 'tier' => 'krg', 'status' => 'learned',
            'requires_announcement' => false, 'relevance' => 'Test fixture relevance.',
            'sources' => [['url' => 'https://gov.krd/fixture-page', 'fetched_at' => '2027-02-01T10:00:00Z', 'source_id' => $sourceId]],
        ]],
        'memo_artifact_id' => $memoId,
        'coverage' => ['registry' => 'empty', 'web_search' => 'not_configured', 'web_fetch' => 'used'],
    ];
}

/** @return array<string, mixed> a W2 v2 assess output */
function rvAssess(?string $strategyId = null): array
{
    return [
        'recommendations' => [[
            'occasion' => 'Fixture occasion', 'occasion_id' => null, 'date' => '2027-03-21', 'angle' => 'A fixture angle', 'rationale' => 'Fixture rationale.',
            'formats' => ['graphic'], 'lead_time_days' => 10, 'risks' => [], 'source_ids' => [],
        ]],
        'not_recommended' => [],
        'strategy_artifact_id' => $strategyId,
    ];
}

/** The agent service's completion report for the step's current session (service token plus the step's JWT). */
function rvComplete(object $t, RunStep $step, array $envelope): TestResponse
{
    return test()->flushHeaders()->postJson("/internal/v1/steps/{$step->id}/complete", [
        'structured_output' => $envelope,
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        'model_usage' => ['claude-sonnet-5-5' => ['inputTokens' => 10, 'outputTokens' => 5, 'costUSD' => 0.1]],
        'total_cost_usd_estimate' => 0.1,
        'num_turns' => 2,
        'session_id' => (string) $step->session_id,
    ], ['Authorization' => 'Bearer '.config('orbit.service_token'), 'X-Capability-Token' => rvJwt($t, $step)]);
}
