<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';

use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Roles\Application\AgencyIdentity;
use App\Modules\Roles\Application\LoadRolePrompts;
use App\Modules\Roles\Application\ResolveStepPrompt;
use App\Modules\Roles\Domain\InvalidRolePrompt;
use App\Modules\Roles\Domain\RolePromptDefinition;
use App\Modules\Roles\Infrastructure\Role;
use App\Modules\Roles\Infrastructure\RolePromptVersion;
use App\Modules\Shared\Contracts\StepStartPayload;
use App\Modules\Workflows\Domain\InvalidWorkflowDefinition;
use App\Modules\Workflows\Domain\StructuredOutputSchema;
use App\Modules\Workflows\Domain\WorkflowDefinition;
use App\Modules\Workflows\Infrastructure\Blocker;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

/*
 * p1.roles_v0, Roles: the role catalog and immutable prompt versions, the loader's rules, and the
 * step start carrying prompt_version, system_prompt and agents; the W2 v2 schemas.
 */

beforeEach(function (): void {
    Queue::fake();
    $this->agent = fakeAgent();
    $this->client = makeClient('Roles Client');
});

/** A copy of database/roles in a temp directory, with optional extra prompt files. */
function rvRolesDir(array $extra = []): string
{
    $dir = sys_get_temp_dir().'/orbit-roles-'.bin2hex(random_bytes(6));
    File::copyDirectory(database_path('roles'), $dir);
    foreach ($extra as $path => $data) {
        File::ensureDirectoryExists(dirname("{$dir}/prompts/{$path}"));
        file_put_contents("{$dir}/prompts/{$path}", '<?php return '.var_export($data, true).';');
    }

    return $dir;
}

/** @return array<string, mixed> the stored researcher v1 file */
function rvResearcherV1(): array
{
    return require database_path('roles/prompts/researcher/v1.php');
}

it('loads every role of docs/AGENTS.md and the Researcher and Strategist prompts, and is safe to run twice', function (): void {
    $first = asOwner(fn () => app(LoadRolePrompts::class)->handle());
    $second = asOwner(fn () => app(LoadRolePrompts::class)->handle());

    expect($first['loaded'])->toBe(['account_lead@1', 'ads_analyst@1', 'creative_director@1', 'designer@1', 'designer@2', 'localizer@1', 'producer@1', 'researcher@1', 'researcher@2', 'reviewer@1', 'reviewer@2', 'strategist@1', 'writer@1'])
        ->and($first['active'])->toBe(['account_lead@1', 'ads_analyst@1', 'creative_director@1', 'designer@2', 'localizer@1', 'producer@1', 'researcher@2', 'reviewer@2', 'strategist@1', 'writer@1'])
        ->and($second['loaded'])->toBe([])
        ->and($second['unchanged'])->toBe(['account_lead@1', 'ads_analyst@1', 'creative_director@1', 'designer@1', 'designer@2', 'localizer@1', 'producer@1', 'researcher@1', 'researcher@2', 'reviewer@1', 'reviewer@2', 'strategist@1', 'writer@1']);
    $roles = asOwner(fn () => Role::query()->orderBy('key')->get()->keyBy('key'));
    expect($roles->keys()->all())->toEqualCanonicalizing(['director', 'account_lead', 'researcher', 'strategist', 'creative_director', 'writer', 'localizer', 'designer', 'reviewer', 'producer', 'ads_analyst', 'template_studio'])
        ->and([$roles['researcher']->default_model, $roles['researcher']->default_effort, $roles['researcher']->department])->toBe(['claude-sonnet-5-5', 'medium', 'Research & Strategy'])
        ->and([$roles['strategist']->default_model, $roles['strategist']->default_effort])->toBe(['claude-opus-5-5', 'high'])
        ->and([$roles['template_studio']->kind, $roles['template_studio']->default_model])->toBe(['codex', null]);

    $researcher = asOwner(fn () => RolePromptVersion::query()->where('label', 'researcher@2')->sole());
    expect($researcher->status)->toBe('active')
        ->and($researcher->tools)->toBe(['context_read', 'knowledge_search', 'web_search', 'web_fetch', 'artifact_write'])
        ->and(array_keys($researcher->agents))->toBe(['source_reader'])
        ->and($researcher->agents['source_reader'])->toMatchArray(['model' => 'claude-haiku-5-5', 'maxTurns' => 8, 'tools' => ['mcp__orbit__web_fetch', 'mcp__orbit__knowledge_search']])
        ->and(array_keys($researcher->agents['source_reader']))->each->toBeIn(RolePromptDefinition::AGENT_FIELDS);
    // The prompt follows the docs/AGENTS.md outline: identity, rules, untrusted content, denials, output, budget.
    foreach (['# Who you are', '# How you work', 'untrusted-source', '# Denials and failures', 'open_questions', 'summary_for_next_role', '# Budget'] as $section) {
        expect($researcher->system_prompt)->toContain($section);
    }
    $strategist = asOwner(fn () => RolePromptVersion::query()->where('label', 'strategist@1')->sole());
    expect($strategist->tools)->toBe(['context_read', 'knowledge_search', 'artifact_read', 'artifact_write', 'approval_request'])
        ->and($strategist->agents)->toBe([])
        ->and(DB::selectOne("select jsonb_typeof(agents) as t from role_prompt_versions where label = 'strategist@1'")->t)->toBe('object');
});

it('keeps a stored prompt version immutable: only active to retired, never edited, never deleted', function (): void {
    asOwner(fn () => app(LoadRolePrompts::class)->handle());

    $edit = fn (string $sql) => fn () => asOwner(fn () => DB::transaction(fn () => DB::update($sql)));
    expect($edit("update role_prompt_versions set system_prompt = 'changed' where label = 'researcher@2'"))->toThrow(QueryException::class, 'immutable')
        ->and($edit("update role_prompt_versions set agents = '{}'::jsonb where label = 'researcher@2'"))->toThrow(QueryException::class, 'immutable')
        ->and($edit("update role_prompt_versions set version = 9, label = 'researcher@9' where label = 'researcher@2'"))->toThrow(QueryException::class, 'immutable')
        ->and(fn () => asOwner(fn () => DB::transaction(fn () => DB::delete("delete from role_prompt_versions where label = 'researcher@2'"))))->toThrow(QueryException::class, 'permission denied');

    asOwner(fn () => DB::update("update role_prompt_versions set status = 'retired', retired_at = now() where label = 'researcher@2'"));
    expect($edit("update role_prompt_versions set status = 'active', retired_at = null where label = 'researcher@2'"))->toThrow(QueryException::class, 'cannot move');
    // One active version per role.
    expect(fn () => asOwner(fn () => DB::transaction(fn () => DB::insert(
        "insert into role_prompt_versions (id, role_key, version, label, system_prompt, agents, tools, checksum, status, activated_at, created_at, updated_at)
         values (gen_random_uuid(), 'strategist', 2, 'strategist@2', 'x', '{}', '[]', 'x', 'active', now(), now(), now())",
    ))))->toThrow(QueryException::class, 'role_prompt_versions_one_active');
});

it('refuses a changed file under a loaded version, and activates a new version while retiring the old one', function (): void {
    asOwner(fn () => app(LoadRolePrompts::class)->handle());
    $changed = rvResearcherV1();
    $changed['system_prompt'] .= "\nOne more rule.";
    $dir = rvRolesDir(['researcher/v1.php' => $changed]);
    expect(fn () => asOwner(fn () => app(LoadRolePrompts::class)->handle($dir)))->toThrow(InvalidRolePrompt::class, 'already stored with different content');

    $v2 = rvResearcherV1();
    $v2['version'] = 3;
    $v2['system_prompt'] .= "\nVersion three.";
    $report = asOwner(fn () => app(LoadRolePrompts::class)->handle(rvRolesDir(['researcher/v3.php' => $v2])));
    expect($report['loaded'])->toBe(['researcher@3'])->and($report['active'])->toContain('researcher@3');
    $rows = asOwner(fn () => RolePromptVersion::query()->where('role_key', 'researcher')->orderBy('version')->get());
    expect($rows->map(fn ($r) => [$r->label, $r->status, $r->retired_at !== null])->all())->toBe([['researcher@1', 'retired', true], ['researcher@2', 'retired', true], ['researcher@3', 'active', false]]);
});

it('refuses prompt files that break the role rules', function (array $override, string $message): void {
    $data = array_replace(rvResearcherV1(), $override);
    expect(fn () => RolePromptDefinition::fromArray($data, 'test'))->toThrow(InvalidRolePrompt::class, $message);
})->with([
    'a tool outside the role row' => [['tools' => ['context_read', 'image_generate']], 'image_generate needs a scope outside the researcher row'],
    'an unknown tool' => [['tools' => ['context_read', 'shell_exec']], 'bare tool names'],
    'no context_read' => [['tools' => ['knowledge_search']], 'must include context_read'],
    'an unknown role' => [['role_key' => 'hacker'], 'not in the capability matrix'],
    'an undocumented subagent field' => [['agents' => ['source_reader' => ['description' => 'd', 'prompt' => 'p', 'tools' => ['mcp__orbit__web_fetch'], 'model' => 'claude-haiku-5-5', 'maxTurns' => 8, 'permissionMode' => 'bypassPermissions']]], 'undocumented fields: permissionMode'],
    'a subagent tool outside the row' => [['agents' => ['source_reader' => ['description' => 'd', 'prompt' => 'p', 'tools' => ['mcp__orbit__publish_schedule'], 'model' => 'claude-haiku-5-5', 'maxTurns' => 8]]], 'outside the role\'s row'],
    'a subagent with a built-in tool' => [['agents' => ['source_reader' => ['description' => 'd', 'prompt' => 'p', 'tools' => ['Bash'], 'model' => 'claude-haiku-5-5', 'maxTurns' => 8]]], 'mcp__orbit__ tool names'],
    'a subagent inheriting every tool' => [['agents' => ['source_reader' => ['description' => 'd', 'prompt' => 'p', 'model' => 'claude-haiku-5-5', 'maxTurns' => 8]]], 'tools must be a non-empty list'],
    'a subagent without a turn cap' => [['agents' => ['source_reader' => ['description' => 'd', 'prompt' => 'p', 'tools' => ['mcp__orbit__web_fetch'], 'model' => 'claude-haiku-5-5']]], 'maxTurns'],
    'an unknown key' => [['schema' => []], 'unknown keys: schema'],
]);

it('sends prompt_version, system_prompt and agents in step_start, and records the version on the step', function (): void {
    rvLoad();
    $run = rvRun($this->client);
    rvTick();
    $discover = rvStep($run, 'discover');
    $start = $this->agent->startFor($discover->id);
    $stored = asOwner(fn () => RolePromptVersion::query()->where('label', 'researcher@2')->sole());

    expect([$start->promptVersion, $start->systemPrompt, $discover->prompt_version])->toBe(['researcher@2', AgencyIdentity::fill($stored->system_prompt), 'researcher@2'])
        ->and(array_keys($start->agents))->toBe(['source_reader'])
        ->and($start->agents['source_reader'])->toEqual($stored->agents['source_reader']);
    // The body the agent service receives round-trips through the contract DTO.
    $body = json_decode((string) json_encode($start->toArray()), true);
    expect($body['prompt_version'])->toBe('researcher@2')
        ->and($body['system_prompt'])->toBe(AgencyIdentity::fill($stored->system_prompt))
        ->and($body['agents']['source_reader']['maxTurns'])->toBe(8)
        ->and(StepStartPayload::fromArray($body)->agents)->toEqual($start->agents);

    rvComplete($this, $discover, rvEnvelope(rvDiscover()))->assertOk();
    rvTick();
    $assess = rvStep($run, 'assess');
    $next = $this->agent->startFor($assess->id);
    expect([$next->promptVersion, $assess->prompt_version])->toBe(['strategist@1', 'strategist@1'])
        ->and($next->agents)->toBe([])
        ->and(json_encode($next->toArray()))->toContain('"agents":{}');
});

it('reuses the recorded prompt version for later starts even after a new version is loaded', function (): void {
    rvLoad();
    $run = rvRun($this->client);
    // A step row that already ran with researcher@1 (a recovery or revise attempt copies the version).
    asOwner(fn () => RunStep::query()->whereKey(rvStep($run, 'discover')->id)->update(['prompt_version' => 'researcher@1']));
    $v2 = rvResearcherV1();
    $v2['version'] = 3;
    $v2['system_prompt'] .= "\nVersion three.";
    asOwner(fn () => app(LoadRolePrompts::class)->handle(rvRolesDir(['researcher/v3.php' => $v2])));

    rvTick();
    $start = $this->agent->startFor(rvStep($run, 'discover')->id);
    expect($start->promptVersion)->toBe('researcher@1')->and($start->systemPrompt)->not->toContain('Version three.');

    // A fresh run starts with the active version.
    $other = rvRun($this->client, 'rv-run-2');
    rvTick();
    expect($this->agent->startFor(rvStep($other, 'discover')->id)->promptVersion)->toBe('researcher@3');
});

it('blocks a step whose recorded prompt version is not stored, and sends nothing', function (): void {
    rvLoad();
    $run = rvRun($this->client);
    $discover = rvStep($run, 'discover');
    asOwner(fn () => RunStep::query()->whereKey($discover->id)->update(['prompt_version' => 'researcher@99']));

    expect(rvTick()['blocked'])->toBe([$discover->id])
        ->and($this->agent->starts)->toBe([]);
    $blocker = asOwner(fn () => Blocker::query()->where('step_id', $discover->id)->sole());
    expect([$blocker->reason_code, $blocker->detail['error']])->toBe(['policy', 'prompt_version_missing']);
});

it('sends null prompt fields and no agents for a role without a stored prompt', function (): void {
    rvLoad(roles: false);
    $run = rvRun($this->client);
    rvTick();
    $start = $this->agent->startFor(rvStep($run, 'discover')->id);

    expect([$start->promptVersion, $start->systemPrompt, $start->agents, rvStep($run, 'discover')->prompt_version])->toBe([null, null, [], null]);
});

it('drops a subagent whose tools the step token does not grant', function (): void {
    asOwner(fn () => app(LoadRolePrompts::class)->handle());
    $resolve = app(ResolveStepPrompt::class);

    $full = asOwner(fn () => $resolve->handle('researcher', null, [CapabilityScope::ContextRead, CapabilityScope::KnowledgeRead, CapabilityScope::WebRead]));
    $noWeb = asOwner(fn () => $resolve->handle('researcher', null, [CapabilityScope::ContextRead, CapabilityScope::KnowledgeRead]));

    expect(array_keys($full->agents))->toBe(['source_reader'])
        ->and($noWeb->agents)->toBe([])
        ->and($noWeb->label)->toBe('researcher@2');
});

it('researcher@2 names every allowlisted domain, tells the Researcher to delegate reading to source_reader, and keeps v1 unchanged', function (): void {
    asOwner(fn () => app(LoadRolePrompts::class)->handle());
    $v1 = asOwner(fn () => RolePromptVersion::query()->where('label', 'researcher@1')->sole());
    $v2 = asOwner(fn () => RolePromptVersion::query()->where('label', 'researcher@2')->sole());

    expect($v2->status)->toBe('active')->and($v1->status)->toBe('retired');
    foreach ((array) config('orbit.research_sources.domains') as $domain) {
        expect($v2->system_prompt)->toContain((string) $domain);
    }
    expect($v2->system_prompt)->toContain('subagent_type: "source_reader"')
        ->and($v2->system_prompt)->toContain('Any other host is refused')
        ->and($v2->tools)->toBe($v1->tools)
        ->and($v2->agents)->toEqual($v1->agents);
});

describe('W2 v2 output schemas', function (): void {
    it('load, use no format or draft-07-incompatible keyword, and accept the example outputs', function (): void {
        rvLoad(roles: false);
        $definition = app(WorkflowDefinitions::class)->latestActive('occasion_brief');
        expect($definition->version)->toBe(2);
        $json = (string) file_get_contents(database_path('workflows/occasion_brief.json'));
        expect($json)->not->toContain('"format"');
        foreach (StructuredOutputSchema::NOT_DRAFT_07 as $keyword) {
            expect($json)->not->toContain("\"{$keyword}\"");
        }

        $valid = fn (string $step, array $output) => StructuredOutputSchema::validate(json_decode((string) json_encode(rvEnvelope($output))), $definition->step($step)->envelopeSchema());
        expect($valid('discover', rvDiscover('019a4b2c-7d20-7a3e-9f00-1c2d3e4f5a60', '019a4b2c-7d21-7a3e-9f00-1c2d3e4f5a61')))->toBe([])
            ->and($valid('assess', rvAssess('019a4b2c-7d22-7a3e-9f00-1c2d3e4f5a62')))->toBe([])
            // An empty recommendation list is allowed: the Strategist must not invent content.
            ->and($valid('assess', ['recommendations' => [], 'not_recommended' => [], 'strategy_artifact_id' => null]))->toBe([])
            ->and($valid('discover', array_replace(rvDiscover(), ['coverage' => ['registry' => 'used']])))->not->toBe([])
            ->and($valid('discover', array_replace(rvDiscover(), ['window' => ['from' => '1 March', 'to' => '2027-05-31']])))->not->toBe([]);

        // The steps narrow their tokens to the phase plan's tools.
        expect(array_map(fn ($s) => $s->value, $definition->step('discover')->tokenScopes()))->toEqualCanonicalizing(['context:read', 'knowledge:read', 'web:read', 'artifact:write'])
            ->and(array_map(fn ($s) => $s->value, $definition->step('assess')->tokenScopes()))->toEqualCanonicalizing(['context:read', 'knowledge:read', 'artifact:read', 'artifact:write', 'approval:request']);
    });

    it('refuses a step schema with a keyword the SDK\'s draft-07 validator reads differently', function (array $schema, string $keyword): void {
        $data = json_decode((string) file_get_contents(database_path('workflows/occasion_brief.json')), true);
        $data['steps'][0]['output_schema']['properties']['extra'] = $schema;
        expect(fn () => WorkflowDefinition::fromArray($data, 3600))->toThrow(InvalidWorkflowDefinition::class, $keyword);
    })->with([
        'prefixItems' => [['type' => 'array', 'prefixItems' => [['type' => 'string']]], 'prefixItems'],
        '$defs' => [['$defs' => ['a' => ['type' => 'string']], 'type' => 'string'], '$defs'],
        'dependentRequired' => [['type' => 'object', 'dependentRequired' => ['a' => ['b']]], 'dependentRequired'],
        'unevaluatedProperties' => [['type' => 'object', 'unevaluatedProperties' => false], 'unevaluatedProperties'],
        'tuple items' => [['type' => 'array', 'items' => [['type' => 'string']]], 'items'],
    ]);
});
