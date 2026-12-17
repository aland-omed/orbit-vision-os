<?php

declare(strict_types=1);

use App\Modules\Events\Application\ConsumeAgentEvents;
use App\Modules\Events\Domain\StepNotReady;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Events\Infrastructure\OfficeEventBroadcast;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Str;

/*
 * Shared agent event fixtures (written by the agent service, services/agent/src/contracts):
 * `contracts/fixtures/agent_event*.json` must be recorded by ConsumeAgentEvents::recordEntry, and
 * every file in `contracts/fixtures/invalid/agent_event/` must be refused. Each fixture that names a
 * step gets a step row with that id, the fixture's session and the actor's role, so a fixture is
 * refused only for its own flaw, never for missing context. The fixtures are required: a missing
 * set fails the test instead of skipping it.
 */

/** @return list<string> */
function agentEventFixtures(string $pattern): array
{
    return glob(base_path($pattern)) ?: [];
}

/** A step row matching what the fixture claims, in a running run. */
function agentEventFixtureStep(array $event): void
{
    $stepId = $event['step_id'] ?? null;
    if (! is_string($stepId) || ! Str::isUuid($stepId) || asOwner(fn () => RunStep::query()->whereKey($stepId)->exists())) {
        return;
    }
    $actor = is_string($event['actor'] ?? null) ? $event['actor'] : 'role:researcher';
    $role = $actor === 'codex' ? 'template_studio' : (str_starts_with($actor, 'role:') ? substr($actor, 5) : 'researcher');
    $runId = is_string($event['run_id'] ?? null) && Str::isUuid($event['run_id']) ? strtolower($event['run_id']) : (string) Str::uuid7();
    $client = makeClient('Fixture client '.substr($stepId, 0, 8));
    asOwner(function () use ($runId, $client, $stepId, $role, $event): void {
        // The fixture's own ids: `id` is not mass assignable, so they are forced.
        if (! WorkflowRun::query()->whereKey($runId)->exists()) {
            (new WorkflowRun)->forceFill(['id' => $runId, 'client_id' => $client->id, 'definition_key' => 'w2_research', 'status' => 'running', 'budget_usd' => '1.0000', 'idempotency_key' => 'fixture:'.$runId])->save();
        }
        (new RunStep)->forceFill([
            'id' => strtolower($stepId), 'run_id' => $runId, 'key' => 'fixture', 'role_key' => preg_match('/^[a-z_]{1,64}$/', $role) === 1 ? $role : 'researcher',
            'status' => 'running', 'session_id' => is_string($event['session_id'] ?? null) ? $event['session_id'] : null,
        ])->save();
    });
}

beforeEach(function (): void {
    EventBus::fake([OfficeEventBroadcast::class]);
});

it('records every valid shared agent event fixture', function (): void {
    $files = agentEventFixtures('contracts/fixtures/agent_event*.json');
    expect($files)->not->toBeEmpty('contracts/fixtures/agent_event*.json are missing; they come from the agent service (merged in 41e1c68)');
    foreach ($files as $file) {
        $json = (string) file_get_contents($file);
        $event = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        agentEventFixtureStep($event);
        $recorded = app(ConsumeAgentEvents::class)->recordEntry(['event' => $json]);
        expect($recorded)->toBeInstanceOf(Event::class, basename($file))
            ->and($recorded->id)->toBe($event['id'], basename($file));
    }
});

it('refuses every invalid shared agent event fixture', function (): void {
    $files = agentEventFixtures('contracts/fixtures/invalid/agent_event/*.json');
    expect($files)->not->toBeEmpty('contracts/fixtures/invalid/agent_event/*.json are missing; they come from the agent service (merged in 41e1c68)');
    foreach ($files as $file) {
        $json = (string) file_get_contents($file);
        $event = json_decode($json, true);
        if (is_array($event)) {
            agentEventFixtureStep($event);
        }
        $refused = false;
        try {
            app(ConsumeAgentEvents::class)->recordEntry(['event' => $json]);
        } catch (InvalidArgumentException|TypeError|ValueError|StepNotReady) {
            $refused = true;
        }
        expect($refused)->toBeTrue(basename($file).' was recorded');
    }
});
