<?php

declare(strict_types=1);

namespace App\Modules\Costs\Console;

use App\Modules\Costs\Application\CacheAudit;
use Illuminate\Console\Command;

/** `php artisan orbit:costs:cache-audit` (p7.cost_opt): stable-prefix share of context packs and prompt cacheability. */
final class CacheAuditCommand extends Command
{
    protected $signature = 'orbit:costs:cache-audit {--sample=200 : How many recent context packs to read}';

    protected $description = 'Audit context packs and role prompts for prompt caching (stable prefix first).';

    public function handle(CacheAudit $audit): int
    {
        $r = $audit->run(max(1, (int) $this->option('sample')));
        $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $bad = $r['packs']['unordered'] > 0 || $r['misrouted_classifiers'] !== [] || array_filter($r['prompts'], fn (array $p): bool => $p['problems'] !== []) !== [];

        return $bad ? self::FAILURE : self::SUCCESS;
    }
}
