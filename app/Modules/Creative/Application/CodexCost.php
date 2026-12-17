<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application;

use App\Modules\Costs\Application\RecordCost;
use App\Modules\Costs\Domain\CostEntry;
use App\Modules\Costs\Domain\Usd;
use App\Modules\Creative\Infrastructure\TemplateTask;

/**
 * Turns the usage of `turn.completed` into an estimated ledger row, but only with configured per-million-token
 * rates (`orbit.codex.rates_usd_per_mtok`). Without a rate the usage is kept on the task, accounting stays
 * `unknown`, and no zero-cost row is written (docs/PRINCIPLES.md rule 7, docs/API-CONTRACTS.md accounting). `input_tokens`
 * is taken as including the cached tokens, as OpenAI reports them.
 */
final readonly class CodexCost
{
    public function __construct(private RecordCost $record) {}

    /** @param array<string, int> $usage */
    public function handle(TemplateTask $task, array $usage, string $model): void
    {
        if (config('orbit.execution_mode') === 'subscription_only') {
            $task->forceFill(['accounting_status' => 'unknown'])->save();

            return;
        }
        $rates = (array) config('orbit.codex.rates_usd_per_mtok');
        $input = $usage['input_tokens'] ?? 0;
        $cached = min($usage['cached_input_tokens'] ?? 0, $input);
        $output = $usage['output_tokens'] ?? 0;
        $usd = self::estimate($rates, $input, $cached, $output);
        if ($usd === null) {
            $task->forceFill(['accounting_status' => 'unknown'])->save();

            return;
        }
        $this->record->handle(new CostEntry(
            provider: 'openai',
            model: $model,
            operation: 'codex.task',
            usdEstimate: $usd,
            idempotencyKey: "codex-task:{$task->id}",
            inputTokens: $input - $cached,
            outputTokens: $output,
            cacheReadTokens: $cached,
            cacheWriteTokens: $usage['cache_write_input_tokens'] ?? 0,
            clientId: $task->client_id,
        ));
        $task->forceFill(['accounting_status' => 'estimated', 'usd_estimate' => (string) $usd])->save();
    }

    /** @param array<string, mixed> $rates */
    public static function estimate(array $rates, int $input, int $cached, int $output): ?Usd
    {
        foreach (['input', 'output'] as $k) {
            if (! is_numeric($rates[$k] ?? null)) {
                return null;
            }
        }
        $cachedRate = is_numeric($rates['cached_input'] ?? null) ? (float) $rates['cached_input'] : (float) $rates['input'];
        // USD per million tokens equals micro-USD per token.
        $micros = (int) round(($input - $cached) * (float) $rates['input'] + $cached * $cachedRate + $output * (float) $rates['output']);

        return Usd::of(sprintf('%d.%06d', intdiv($micros, 1_000_000), $micros % 1_000_000));
    }
}
