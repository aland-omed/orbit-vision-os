<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use App\Modules\Costs\Domain\Usd;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\RoleScopes;
use InvalidArgumentException;
use Opis\JsonSchema\Exceptions\SchemaException;

/**
 * A versioned workflow definition from database/workflows/*.json, validated against the rules in
 * docs/WORKFLOWS.md ("Definition file format"). Immutable once loaded.
 */
final readonly class WorkflowDefinition
{
    /** Approval kinds from docs/PROTOCOLS.md section 7, plus `brief` for W2. */
    public const APPROVAL_KINDS = ['concept', 'script', 'graphic', 'plan', 'publish', 'ad_change', 'facts', 'brief', 'brand_kit', 'report'];

    public const EFFORTS = ['low', 'medium', 'high'];

    /** Recovery gives a step at most this many attempts (RecoverInterruptedRuns::MAX_ATTEMPTS). */
    public const MAX_ATTEMPTS = 3;

    /**
     * Definitions whose key starts with this live in database/workflows/testing and are driven by
     * the local office test endpoint; the dispatcher never starts their steps.
     */
    public const TESTING_PREFIX = 'testing_';

    /**
     * "Ask this role" definitions (database/workflows/ask, p1.agent_panel): every step must declare
     * its scopes, read-only ones only, so an ask token can never write (rule 3).
     */
    public const ASK_PREFIX = 'ask_';

    /** The scopes an ask step may hold: reads only. */
    public const ASK_SCOPES = ['context:read', 'graph:read', 'knowledge:read', 'artifact:read', 'web:read', 'ads:read'];

    /** @param list<StepDefinition> $steps in definition order */
    public function __construct(
        public string $key,
        public int $version,
        public string $name,
        public Usd $budgetUsd,
        public bool $requiresClient,
        public array $steps,
    ) {}

    public function step(string $key): StepDefinition
    {
        foreach ($this->steps as $step) {
            if ($step->key === $key) {
                return $step;
            }
        }
        throw new InvalidArgumentException("Workflow {$this->key} v{$this->version} has no step {$key}.");
    }

    /**
     * @param  array<mixed>  $data
     * @param  int|null  $maxDeadlineSeconds  the capability token TTL when loading; null when reading a
     *                                        loaded version, whose environment-dependent limits were
     *                                        checked at load and are checked again at start (review M5)
     *
     * @throws InvalidWorkflowDefinition
     */
    public static function fromArray(array $data, ?int $maxDeadlineSeconds): self
    {
        $key = $data['key'] ?? null;
        if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1) {
            throw InvalidWorkflowDefinition::because('?', 'key must be snake case, up to 64 characters');
        }
        $fail = fn (string $reason): InvalidWorkflowDefinition => InvalidWorkflowDefinition::because($key, $reason);

        $version = $data['version'] ?? null;
        if (! is_int($version) || $version < 1) {
            throw $fail('version must be a positive integer');
        }
        $name = $data['name'] ?? null;
        if (! is_string($name) || $name === '' || mb_strlen($name) > 255) {
            throw $fail('name must be 1 to 255 characters');
        }
        $budget = self::amount($data['budget_usd'] ?? null, 'budget_usd', $fail);
        $requiresClient = $data['requires_client'] ?? null;
        if (! is_bool($requiresClient)) {
            throw $fail('requires_client must be a boolean');
        }
        $rawSteps = $data['steps'] ?? null;
        if (! is_array($rawSteps) || $rawSteps === [] || ! array_is_list($rawSteps)) {
            throw $fail('steps must be a non-empty list');
        }

        $steps = [];
        $seen = [];
        $ceilings = Usd::zero();
        foreach ($rawSteps as $i => $raw) {
            if (! is_array($raw)) {
                throw $fail("steps[{$i}] must be an object");
            }
            $step = self::parseStep($raw, $i, $seen, $maxDeadlineSeconds, $fail);
            $seen[] = $step->key;
            $ceilings = $ceilings->plus($step->ceiling());
            $steps[] = $step;
        }
        if ($ceilings->greaterThan($budget)) {
            throw $fail("step ceilings ({$ceilings}) exceed budget_usd ({$budget})");
        }
        self::assertGatedStepsHaveNoSiblings($steps, $fail);
        self::assertParallelGroupsStartTogether($steps, $fail);
        if (str_starts_with($key, self::ASK_PREFIX)) {
            foreach ($steps as $step) {
                if ($step->scopes === null) {
                    throw $fail("step {$step->key}: an ask definition must declare read-only scopes");
                }
                foreach ($step->scopes as $scope) {
                    if (! in_array($scope->value, self::ASK_SCOPES, true)) {
                        throw $fail("step {$step->key}: scope {$scope->value} is not a read scope; an ask step may only read");
                    }
                }
            }
        }

        return new self($key, $version, $name, $budget, $requiresClient, $steps);
    }

    /**
     * @param  array<mixed>  $raw
     * @param  list<string>  $earlier  keys of the steps before this one
     * @param  callable(string): InvalidWorkflowDefinition  $fail
     */
    private static function parseStep(array $raw, int $i, array $earlier, ?int $maxDeadlineSeconds, callable $fail): StepDefinition
    {
        $key = $raw['key'] ?? null;
        if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1) {
            throw $fail("steps[{$i}].key must be snake case");
        }
        if (in_array($key, $earlier, true)) {
            throw $fail("step {$key} is defined twice");
        }
        $at = "step {$key}";

        $role = $raw['role'] ?? null;
        try {
            RoleScopes::forRole(is_string($role) ? $role : '');
        } catch (InvalidArgumentException) {
            throw $fail("{$at}: role must be a role in the capability matrix");
        }
        assert(is_string($role));
        $model = $raw['model'] ?? null;
        if (! is_string($model) || preg_match('/^claude-[a-z0-9.-]{1,64}$/', $model) !== 1) {
            throw $fail("{$at}: model must be a Claude model id");
        }
        $effort = $raw['effort'] ?? null;
        if (! in_array($effort, self::EFFORTS, true)) {
            throw $fail("{$at}: effort must be low, medium or high");
        }
        $inputFrom = $raw['input_from'] ?? null;
        if (! is_array($inputFrom) || ! array_is_list($inputFrom)) {
            throw $fail("{$at}: input_from must be a list");
        }
        foreach ($inputFrom as $input) {
            // Only earlier steps: the graph cannot have cycles.
            if (! is_string($input) || ! in_array($input, $earlier, true)) {
                throw $fail("{$at}: input_from may name only earlier steps");
            }
        }
        $brief = $raw['brief'] ?? null;
        if (! is_string($brief) || $brief === '' || mb_strlen($brief) > 4000) {
            throw $fail("{$at}: brief must be 1 to 4000 characters");
        }
        $schema = $raw['output_schema'] ?? null;
        if (! is_array($schema) || $schema === [] || array_is_list($schema)) {
            throw $fail("{$at}: output_schema must be a JSON Schema object");
        }
        $schema = self::stringKeyed($schema, "{$at}: output_schema", $fail);
        try {
            StructuredOutputSchema::assertCompiles(StructuredOutputSchema::envelope($schema));
        } catch (SchemaException $e) {
            throw $fail("{$at}: output_schema does not compile: {$e->getMessage()}");
        }
        try {
            StructuredOutputSchema::assertDraft07Compatible($schema);
        } catch (UnsupportedSchema $e) {
            throw $fail("{$at}: output_schema {$e->getMessage()}");
        }

        $limits = $raw['limits'] ?? null;
        if (! is_array($limits)) {
            throw $fail("{$at}: limits must be an object");
        }
        $maxTurns = $limits['max_turns'] ?? null;
        if (! is_int($maxTurns) || $maxTurns < 1 || $maxTurns > 200) {
            throw $fail("{$at}: limits.max_turns must be 1 to 200");
        }
        $deadline = $limits['deadline_s'] ?? null;
        if (! is_int($deadline) || $deadline < 30 || ($maxDeadlineSeconds !== null && $deadline > $maxDeadlineSeconds)) {
            throw $fail("{$at}: limits.deadline_s must be 30 to ".($maxDeadlineSeconds ?? 'the token TTL').' (the capability token TTL)');
        }
        $maxBudget = self::amount($limits['max_budget_usd'] ?? null, "{$at}: limits.max_budget_usd", $fail);
        if ($maxBudget->isZero()) {
            throw $fail("{$at}: limits.max_budget_usd must be above zero");
        }
        $imageBudget = self::amount($limits['image_budget_usd'] ?? '0', "{$at}: limits.image_budget_usd", $fail);

        $gate = $raw['gate'] ?? null;
        $gateOk = $gate === 'none' || $gate === 'review'
            || (is_string($gate) && str_starts_with($gate, 'approval:') && in_array(substr($gate, 9), self::APPROVAL_KINDS, true));
        if (! $gateOk) {
            throw $fail("{$at}: gate must be none, review or approval:<kind>");
        }
        if ($gate === 'review') {
            // The review loop is a later step (p3); refusing it beats silently skipping the gate.
            throw $fail("{$at}: the review gate is not supported by engine v0");
        }
        $scopes = self::parseScopes($raw, $role, $at, $fail);
        $group = $raw['parallel_group'] ?? null;
        if ($group !== null && (! is_string($group) || preg_match('/^[a-z0-9_]{1,64}$/', $group) !== 1)) {
            throw $fail("{$at}: parallel_group must be null or snake case");
        }
        $rounds = $raw['revision_rounds'] ?? StepDefinition::DEFAULT_REVISION_ROUNDS;
        if (! is_int($rounds) || $rounds < 1 || $rounds > StepDefinition::MAX_REVISION_ROUNDS) {
            throw $fail("{$at}: revision_rounds must be 1 to ".StepDefinition::MAX_REVISION_ROUNDS);
        }
        $retry = $raw['retry'] ?? ['max_attempts' => self::MAX_ATTEMPTS];
        $attempts = is_array($retry) ? ($retry['max_attempts'] ?? null) : null;
        if (! is_int($attempts) || $attempts < 1 || $attempts > self::MAX_ATTEMPTS) {
            throw $fail("{$at}: retry.max_attempts must be 1 to ".self::MAX_ATTEMPTS);
        }

        return new StepDefinition(
            key: $key,
            role: $role,
            model: $model,
            effort: (string) $effort,
            inputFrom: $inputFrom,
            brief: $brief,
            outputSchema: $schema,
            maxTurns: $maxTurns,
            maxBudgetUsd: $maxBudget,
            imageBudgetUsd: $imageBudget,
            deadlineSeconds: $deadline,
            gate: $gate,
            parallelGroup: $group,
            maxAttempts: $attempts,
            scopes: $scopes,
            revisionRounds: $rounds,
        );
    }

    /**
     * The optional `scopes` field: a non-empty list of distinct capability scopes, every one in the
     * role's row of the matrix (a step can narrow its token, never widen it), always with
     * `context:read`, which the step's own heartbeat and context endpoints require.
     *
     * @param  array<mixed>  $raw
     * @param  callable(string): InvalidWorkflowDefinition  $fail
     * @return list<CapabilityScope>|null
     */
    private static function parseScopes(array $raw, string $role, string $at, callable $fail): ?array
    {
        if (! array_key_exists('scopes', $raw)) {
            return null;
        }
        $values = $raw['scopes'];
        if (! is_array($values) || $values === [] || ! array_is_list($values)) {
            throw $fail("{$at}: scopes must be a non-empty list");
        }
        $allowed = RoleScopes::forRole($role);
        $scopes = [];
        foreach ($values as $value) {
            $scope = is_string($value) ? CapabilityScope::tryFrom($value) : null;
            if ($scope === null) {
                throw $fail("{$at}: scopes holds an unknown capability scope");
            }
            if (! in_array($scope, $allowed, true)) {
                throw $fail("{$at}: scope {$scope->value} is not in the {$role} role's row; a step may only narrow its token");
            }
            if (in_array($scope, $scopes, true)) {
                throw $fail("{$at}: scope {$scope->value} is listed twice");
            }
            $scopes[] = $scope;
        }
        if (! in_array(CapabilityScope::ContextRead, $scopes, true)) {
            throw $fail("{$at}: scopes must include context:read (heartbeat and context_read need it)");
        }

        return $scopes;
    }

    /**
     * p2.engine_full: the members of a `parallel_group` become ready together, so they must take
     * exactly the same inputs and none may take another member's output; a group is run
     * by one dispatcher pass, and its dependents (which list every member) wait for all of them.
     *
     * @param  list<StepDefinition>  $steps
     * @param  callable(string): InvalidWorkflowDefinition  $fail
     */
    private static function assertParallelGroupsStartTogether(array $steps, callable $fail): void
    {
        $groups = [];
        foreach ($steps as $step) {
            if ($step->parallelGroup !== null) {
                $groups[$step->parallelGroup][] = $step;
            }
        }
        foreach ($groups as $name => $members) {
            $keys = array_map(fn (StepDefinition $m): string => $m->key, $members);
            $first = $members[0];
            foreach ($members as $member) {
                $a = $member->inputFrom;
                $b = $first->inputFrom;
                sort($a);
                sort($b);
                if ($a !== $b) {
                    throw $fail("parallel_group {$name}: {$member->key} and {$first->key} must have the same input_from");
                }
                if (array_intersect($member->inputFrom, $keys) !== []) {
                    throw $fail("parallel_group {$name}: {$member->key} takes input from a member of its own group");
                }
            }
        }
    }

    /**
     * Review D3: until approvals exist per branch, a gated step may not run beside another step;
     * every other step must be its ancestor or its descendant.
     *
     * @param  list<StepDefinition>  $steps
     * @param  callable(string): InvalidWorkflowDefinition  $fail
     */
    private static function assertGatedStepsHaveNoSiblings(array $steps, callable $fail): void
    {
        $inputs = [];
        foreach ($steps as $step) {
            $inputs[$step->key] = $step->inputFrom;
        }
        $ancestors = function (string $key) use (&$ancestors, $inputs): array {
            $found = [];
            foreach ($inputs[$key] as $parent) {
                $found = [...$found, $parent, ...$ancestors($parent)];
            }

            return array_values(array_unique($found));
        };
        foreach ($steps as $gated) {
            if ($gated->approvalKind() === null) {
                continue;
            }
            $mine = $ancestors($gated->key);
            foreach ($steps as $other) {
                if ($other->key === $gated->key || in_array($other->key, $mine, true) || in_array($gated->key, $ancestors($other->key), true)) {
                    continue;
                }
                throw $fail("gated step {$gated->key} has a parallel sibling {$other->key}; an approval gate must be the only branch");
            }
        }
    }

    /**
     * @param  array<mixed>  $value
     * @param  callable(string): InvalidWorkflowDefinition  $fail
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $value, string $field, callable $fail): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            if (! is_string($k)) {
                throw $fail("{$field} must be an object");
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /** @param callable(string): InvalidWorkflowDefinition $fail */
    private static function amount(mixed $value, string $field, callable $fail): Usd
    {
        if (! is_string($value) || preg_match('/^\d{1,6}(\.\d{1,4})?$/', $value) !== 1) {
            throw $fail("{$field} must be a decimal string with up to 4 places");
        }

        return Usd::of($value);
    }
}
