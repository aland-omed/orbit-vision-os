<?php

declare(strict_types=1);

namespace App\Modules\Costs\Application;

use App\Modules\Roles\Infrastructure\RolePromptVersion;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\BuildContextPack;
use App\Modules\Workflows\Infrastructure\ContextPack;
use App\Modules\Workflows\Infrastructure\WorkflowDefinitions;
use Throwable;

/**
 * Prompt caching audit (p7.cost_opt). A cache hit needs the same bytes at the start of the prompt, so
 * anything that changes per step must come after everything that does not.
 *
 * - Context packs: the stable prefix is every key before the first volatile key
 *   (BuildContextPack::VOLATILE_KEYS); a pack is `ordered` when no stable key follows a volatile one.
 * - Role prompts: a prompt that embeds a date, a time or a template placeholder changes per call and
 *   cannot be cached.
 * The audit reads stored rows only and calls no model.
 */
final readonly class CacheAudit
{
    public function __construct(private DatabaseScope $scope, private WorkflowDefinitions $definitions) {}

    /**
     * @param  array<string, mixed>  $content  a context pack's content
     * @return array{ordered: bool, prefix_bytes: int, total_bytes: int, prefix_share: float, first_volatile: string|null}
     */
    public static function auditPack(array $content): array
    {
        $total = strlen((string) json_encode($content));
        $prefix = 0;
        $firstVolatile = null;
        $ordered = true;
        foreach ($content as $key => $value) {
            $volatile = in_array($key, BuildContextPack::VOLATILE_KEYS, true);
            if ($volatile) {
                $firstVolatile ??= (string) $key;
            } elseif ($firstVolatile !== null) {
                $ordered = false;
            }
            if ($firstVolatile === null) {
                $prefix += strlen((string) json_encode([$key => $value])) - 2;
            }
        }

        return ['ordered' => $ordered, 'prefix_bytes' => $prefix, 'total_bytes' => $total, 'prefix_share' => $total === 0 ? 0.0 : round($prefix / $total, 4), 'first_volatile' => $firstVolatile];
    }

    /** @return list<string> reasons a role prompt cannot be cached as a stable prefix */
    public static function promptProblems(string $prompt): array
    {
        $problems = [];
        if (preg_match('/\b(19|20)\d{2}-\d{2}-\d{2}\b/', $prompt) === 1) {
            $problems[] = 'embeds a calendar date';
        }
        if (preg_match('/\b\d{1,2}:\d{2}(:\d{2})?\b/', $prompt) === 1) {
            $problems[] = 'embeds a time of day';
        }
        if (preg_match('/\{\{[^}]*\}\}|\$\{[^}]*\}|<%[^%]*%>/', $prompt) === 1) {
            $problems[] = 'contains a template placeholder';
        }

        return $problems;
    }

    /**
     * Classification steps (config orbit.routing) that do not run on the classification model.
     *
     * @return list<string> `definition.step` keys that are misrouted or missing
     */
    public function misroutedClassifiers(): array
    {
        $bad = [];
        foreach ((array) config('orbit.routing.classification_steps', []) as $definition => $steps) {
            foreach ((array) $steps as $step) {
                try {
                    $model = $this->definitions->latestActive((string) $definition)->step((string) $step)->model;
                } catch (Throwable) {
                    $bad[] = "{$definition}.{$step} (not loaded)";

                    continue;
                }
                if ($model !== config('orbit.routing.classification_model')) {
                    $bad[] = "{$definition}.{$step} ({$model})";
                }
            }
        }

        return $bad;
    }

    /** @return array{packs: array{sampled: int, unordered: int, mean_prefix_share: float|null}, prompts: list<array{role_key: string, version: int, bytes: int, problems: list<string>}>, misrouted_classifiers: list<string>} */
    public function run(int $sample = 200): array
    {
        return $this->scope->runAsOwner(function () use ($sample): array {
            $shares = [];
            $unordered = 0;
            foreach (ContextPack::query()->orderByDesc('created_at')->limit($sample)->get() as $pack) {
                $audit = self::auditPack(BuildContextPack::cacheOrder($pack->content));
                $shares[] = $audit['prefix_share'];
                $unordered += $audit['ordered'] ? 0 : 1;
            }
            $prompts = [];
            foreach (RolePromptVersion::query()->where('status', RolePromptVersion::ACTIVE)->orderBy('role_key')->get() as $v) {
                $prompts[] = ['role_key' => $v->role_key, 'version' => $v->version, 'bytes' => strlen($v->system_prompt), 'problems' => self::promptProblems($v->system_prompt)];
            }

            return ['packs' => ['sampled' => count($shares), 'unordered' => $unordered, 'mean_prefix_share' => $shares === [] ? null : round(array_sum($shares) / count($shares), 4)], 'prompts' => $prompts, 'misrouted_classifiers' => $this->misroutedClassifiers()];
        });
    }
}
