<?php

declare(strict_types=1);

use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Shared\Contracts\ContractViolation;
use App\Modules\Shared\Contracts\StepStartPayload;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Application\LoadWorkflowDefinitions;
use App\Modules\Workflows\Application\StartReadySteps;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Domain\AgentService\AgentReadiness;
use App\Modules\Workflows\Domain\AgentService\AgentService;
use App\Modules\Workflows\Domain\AgentService\AgentServiceUnavailable;
use App\Modules\Workflows\Domain\AgentService\AgentStartNotAccepted;
use App\Modules\Workflows\Domain\AgentService\AgentStartRejected;
use App\Modules\Workflows\Domain\AgentService\AgentTestMode;
use App\Modules\Workflows\Domain\AgentService\InterruptResult;
use App\Modules\Workflows\Domain\IllegalTransition;
use App\Modules\Workflows\Domain\InvalidWorkflowDefinition;
use App\Modules\Workflows\Domain\RunStatus;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Domain\StructuredOutputSchema;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\HttpAgentService;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\StoredWorkflowDefinition;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** @return array<string, mixed> */
function w2Definition(): array
{
    return json_decode((string) file_get_contents(database_path('workflows/occasion_brief.json')), true);
}

function definitionDir(array ...$definitions): string
{
    $dir = sys_get_temp_dir().'/orbit-defs-'.bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($definitions as $d) {
        file_put_contents("{$dir}/{$d['key']}.json", json_encode($d));
    }

    return $dir;
}

describe('definitions loader', function (): void {
    it('loads occasion_brief and client_onboarding from database/workflows and is safe to run twice', function (): void {
        expect(app(LoadWorkflowDefinitions::class)->handle())->toBe(['loaded' => ['ads_review@1', 'carousel@2', 'client_onboarding@1', 'concepts@1', 'graphic@2', 'lessons@1', 'monthly_plan@3', 'monthly_report@1', 'occasion_brief@2', 'production_brief@1', 'publish@1', 'script_package@1', 'script_revision@1', 'weekly_radar@1'], 'unchanged' => []])
            ->and(app(LoadWorkflowDefinitions::class)->handle())->toBe(['loaded' => [], 'unchanged' => ['ads_review@1', 'carousel@2', 'client_onboarding@1', 'concepts@1', 'graphic@2', 'lessons@1', 'monthly_plan@3', 'monthly_report@1', 'occasion_brief@2', 'production_brief@1', 'publish@1', 'script_package@1', 'script_revision@1', 'weekly_radar@1']]);

        $row = StoredWorkflowDefinition::query()->where('key', 'occasion_brief')->sole();
        $definition = WorkflowDefinition::fromArray($row->definition, 3600);
        expect([$row->key, $row->version, (string) $definition->budgetUsd])->toBe(['occasion_brief', 2, '8.000000'])
            ->and(array_map(fn ($s) => [$s->key, $s->role, $s->inputFrom, $s->gate], $definition->steps))->toBe([
                ['discover', 'researcher', [], 'none'],
                ['assess', 'strategist', ['discover'], 'approval:brief'],
            ]);
    });

    it('refuses to change a loaded version', function (): void {
        app(LoadWorkflowDefinitions::class)->handle();
        $changed = w2Definition();
        $changed['name'] = 'Occasion brief, edited';

        app(LoadWorkflowDefinitions::class)->handle(definitionDir($changed));
    })->throws(InvalidWorkflowDefinition::class, 'already loaded with different content');

    it('refuses definitions that break the rules', function (Closure $break, string $message): void {
        $d = w2Definition();
        $break($d);

        expect(fn () => app(LoadWorkflowDefinitions::class)->handle(definitionDir($d)))->toThrow(InvalidWorkflowDefinition::class, $message);
    })->with([
        'unknown role' => [function (array &$d): void {
            $d['steps'][0]['role'] = 'intern';
        }, 'capability matrix'],
        'input from a later step' => [function (array &$d): void {
            $d['steps'][0]['input_from'] = ['assess'];
        }, 'only earlier steps'],
        'ceilings over budget' => [function (array &$d): void {
            $d['budget_usd'] = '6.00';
        }, 'exceed budget_usd'],
        'deadline past the token TTL' => [function (array &$d): void {
            $d['steps'][0]['limits']['deadline_s'] = 7200;
        }, 'capability token TTL'],
        'float amount' => [function (array &$d): void {
            $d['steps'][0]['limits']['max_budget_usd'] = 4.0;
        }, 'decimal string'],
        'unknown approval kind' => [function (array &$d): void {
            $d['steps'][1]['gate'] = 'approval:vibes';
        }, 'gate must be'],
        'review gate not built' => [function (array &$d): void {
            $d['steps'][1]['gate'] = 'review';
        }, 'not supported by engine v0'],
        'schema that does not compile' => [function (array &$d): void {
            $d['steps'][0]['output_schema'] = ['type' => 'banana'];
        }, 'does not compile'],
        'schema reference' => [function (array &$d): void {
            $d['steps'][0]['output_schema']['properties']['window'] = ['$ref' => 'https://example.com/s.json'];
        }, 'self-contained'],
        'nested invalid keyword' => [function (array &$d): void {
            $d['steps'][1]['output_schema']['properties']['recommendations']['items']['properties']['angle']['minLength'] = 'x';
        }, 'minLength'],
        'empty object' => [function (array &$d): void {
            $d['steps'][0]['output_schema']['properties']['window']['properties'] = new stdClass;
        }, 'empty object'],
        'retry above recovery cap' => [function (array &$d): void {
            $d['steps'][0]['retry'] = ['max_attempts' => 5];
        }, 'max_attempts'],
    ]);
});

describe('state machine', function (): void {
    it('allows only the documented step transitions', function (): void {
        expect(StepStatus::Pending->canTransitionTo(StepStatus::Queued))->toBeTrue()
            ->and(StepStatus::Pending->canTransitionTo(StepStatus::Running))->toBeFalse()
            ->and(StepStatus::Queued->canTransitionTo(StepStatus::Completed))->toBeFalse()
            ->and(StepStatus::Running->canTransitionTo(StepStatus::Interrupted))->toBeTrue()
            ->and(StepStatus::Blocked->canTransitionTo(StepStatus::Queued))->toBeTrue()
            ->and(array_filter(StepStatus::cases(), fn (StepStatus $s) => $s->isTerminal()))->toBe([4 => StepStatus::Completed, 5 => StepStatus::Failed, 6 => StepStatus::Interrupted, 7 => StepStatus::Cancelled])
            ->and(RunStatus::AwaitingApproval->canTransitionTo(RunStatus::Completed))->toBeTrue()
            ->and(RunStatus::Completed->canTransitionTo(RunStatus::Running))->toBeFalse();
    });

    it('refuses an illegal transition whichever code saves it', function (): void {
        $run = makeRun(makeClient('A'));
        $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'completed']));

        asOwner(fn () => $step->update(['status' => 'running']));
    })->throws(IllegalTransition::class, 'Step cannot move from completed to running');

    it('refuses an illegal run transition', function (): void {
        $run = makeRun(makeClient('A'));
        asOwner(fn () => $run->transitionTo(RunStatus::Completed));
        asOwner(fn () => $run->transitionTo(RunStatus::Running));
    })->throws(IllegalTransition::class, 'Run cannot move from completed to running');

    it('rejects a status the database does not know', function (): void {
        $run = makeRun(makeClient('A'));
        asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'x', 'role_key' => 'researcher', 'status' => 'thinking']));
    })->throws(QueryException::class, 'run_steps_status_check');
});

describe('structured output envelope', function (): void {
    it('requires every envelope key and no others', function (): void {
        $schema = StructuredOutputSchema::envelope(['type' => 'object']);
        $ok = json_decode('{"summary_for_next_role":"s","output":{},"evidence":[],"confidence":"low","open_questions":[],"requests":[]}');
        $extra = json_decode('{"summary_for_next_role":"s","output":{},"evidence":[],"confidence":"low","open_questions":[],"requests":[],"reasoning":"hidden"}');
        $listOutput = json_decode('{"summary_for_next_role":"s","output":[],"evidence":[],"confidence":"low","open_questions":[],"requests":[]}');

        expect(StructuredOutputSchema::validate($ok, $schema))->toBe([])
            ->and(StructuredOutputSchema::validate($extra, $schema))->not->toBe([])
            ->and(StructuredOutputSchema::validate($listOutput, $schema))->not->toBe([]);
    });
});

describe('context pack endpoint', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        $this->agent = fakeAgent();
        app(LoadWorkflowDefinitions::class)->handle();
        $this->client = makeClient('Client A');
        $run = app(StartWorkflowRun::class)->handle('occasion_brief', $this->client, ['kind' => 'test'], 'ctx-1');
        app(StartReadySteps::class)->handle();
        $this->start = $this->agent->starts[0]['payload'];
        $this->step = asOwner(fn () => RunStep::query()->where('run_id', $run->id)->where('key', 'discover')->sole());
    });

    it('refuses a token for another step of the same client', function (): void {
        $other = app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'researcher', [CapabilityScope::ContextRead], $this->step->run_id, '019a4b2c-7d20-7a3e-9f00-000000000001');

        $this->withToken($other)->getJson("/internal/v1/context/{$this->start->contextPackId}")->assertForbidden()->assertJsonPath('error.code', 'scope');
    });

    it('hides the pack from another client\'s token', function (): void {
        $foreign = tokenFor(makeClient('Client B'), [CapabilityScope::ContextRead]);

        $this->withToken($foreign)->getJson("/internal/v1/context/{$this->start->contextPackId}")->assertNotFound();
    });
});

describe('agent service contract', function (): void {
    it('parses the shared step start fixture and round-trips the payload', function (): void {
        $fixture = contractFixture('step_start');
        $payload = StepStartPayload::fromArray($fixture);

        expect([$payload->roleKey, $payload->maxTurns, $payload->maxBudgetUsd, $payload->promptVersion])->toBe(['researcher', 30, 4.0, null])
            // The fixture predates `system_prompt` (p1.roles_v0): read as null, sent as null.
            ->and(json_decode((string) json_encode($payload->toArray()), true))->toEqual($fixture + ['system_prompt' => null])
            ->and(json_encode($payload->toArray()))->toContain('"agents":{}');
    });

    it('rejects a start payload that breaks the contract', function (): void {
        $fixture = contractFixture('step_start');
        $fixture['limits']['max_turns'] = 0;

        StepStartPayload::fromArray($fixture);
    })->throws(ContractViolation::class, 'limits.max_turns');

    it('reads live, test mode and unreachable from the agent health', function (): void {
        $agent = new HttpAgentService('http://agent.test', 'svc-token', 5);

        Http::fake(['agent.test/health' => Http::sequence()
            ->push(['status' => 'ok', 'credentials' => ['anthropic' => true, 'openai' => false, 'codex' => false]])
            ->push(['status' => 'ok', 'credentials' => ['anthropic' => false]])
            ->push(['status' => 'ok'])
            ->push(['error' => 'unauthorized'], 401)
            ->pushFailedConnection()]);

        expect([$agent->readiness(), $agent->readiness(), $agent->readiness(), $agent->readiness(), $agent->readiness()])
            ->toBe([AgentReadiness::Live, AgentReadiness::TestMode, AgentReadiness::TestMode, AgentReadiness::Unreachable, AgentReadiness::Unreachable]);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer svc-token'));
    });

    it('starts a step with the idempotency key and maps every answer', function (): void {
        $agent = new HttpAgentService('http://agent.test', 'svc-token', 5);
        $payload = StepStartPayload::fromArray(contractFixture('step_start'));
        Http::fake(['agent.test/steps/start' => Http::sequence()
            ->push(['ok' => true, 'data' => ['session_id' => 'sess-1', 'model' => 'claude-sonnet-5-5'], 'error' => null])
            ->push(['ok' => false, 'error' => ['code' => 'test_mode', 'message' => 'no key']], 409)
            ->push(['ok' => false, 'error' => ['code' => 'invalid_input', 'message' => 'bad']], 422)
            ->push(['ok' => false, 'error' => ['code' => 'busy']], 503)
            ->push(['ok' => true, 'data' => ['session_id' => 'has spaces']])
            ->pushFailedConnection()
            ->push(['ok' => false, 'error' => ['code' => 'throttled']], 429)
            ->push(['ok' => false, 'error' => ['code' => 'bad_gateway']], 502)
            ->pushFailedConnection('cURL error 28: Operation timed out after 10001 milliseconds')]);

        $started = $agent->startStep($payload, 'step:x:start');
        expect([$started->sessionId, $started->model])->toBe(['sess-1', 'claude-sonnet-5-5']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Idempotency-Key', 'step:x:start') && (float) $r['limits']['max_budget_usd'] === 4.0 && str_contains($r->body(), '"agents":{}'));

        expect(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentTestMode::class)
            ->and(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentStartRejected::class)
            ->and(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentStartNotAccepted::class)  // 503 busy
            ->and(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentServiceUnavailable::class) // unreadable 2xx
            ->and(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentStartNotAccepted::class)  // host not resolved
            ->and(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentStartNotAccepted::class)  // 429
            ->and(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentServiceUnavailable::class) // 502
            ->and(fn () => $agent->startStep($payload, 'k'))->toThrow(AgentServiceUnavailable::class); // timeout
    });

    it('treats an unknown session as already interrupted', function (): void {
        $agent = new HttpAgentService('http://agent.test', 'svc-token', 5);
        Http::fake(['agent.test/steps/*/interrupt' => Http::sequence()->push(['ok' => true])->push([], 404)->push([], 500)]);

        expect($agent->interruptStep('s1', 2, 'step:s1:interrupt:2'))->toBe(InterruptResult::Aborted)
            ->and($agent->interruptStep('s1', 2, 'step:s1:interrupt:2'))->toBe(InterruptResult::NotFound);
        expect(fn () => $agent->interruptStep('s1', 2, 'step:s1:interrupt:2'))->toThrow(AgentServiceUnavailable::class);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Idempotency-Key', 'step:s1:interrupt:2') && $r['start_count'] === 2);
    });
});

it('binds the HTTP agent service by default', function (): void {
    expect(app(AgentService::class))->toBeInstanceOf(HttpAgentService::class);
});

it('refuses a context pack whose client is not its step\'s client', function (): void {
    $run = makeRun(makeClient('A'));
    $other = makeClient('B');
    $step = asOwner(fn () => RunStep::query()->create(['run_id' => $run->id, 'key' => 'discover', 'role_key' => 'researcher', 'status' => 'queued']));

    asOwner(fn () => ContextPack::query()->create([
        'step_id' => $step->id, 'run_id' => $run->id, 'client_id' => $other->id, 'token_estimate' => 1, 'content' => ['x' => 1],
    ]));
})->throws(QueryException::class, 'does not match the step\'s client');
