<?php

declare(strict_types=1);

namespace App\Modules\Creative\Console;

use App\Modules\Creative\Application\SyncTemplates;
use Illuminate\Console\Command;
use Throwable;

final class SyncTemplatesCommand extends Command
{
    protected $signature = 'templates:sync {--commit= : Full 40-hex commit of services/templates-repo (default: HEAD)}';

    protected $description = 'Register starter templates of a templates-repo commit and record their fixture runs';

    public function handle(SyncTemplates $sync): int
    {
        $commit = $this->option('commit');
        try {
            $rows = $sync->handle(is_string($commit) && $commit !== '' ? $commit : null);
        } catch (Throwable $e) {
            $this->error('templates:sync failed: '.$e->getMessage());

            return self::FAILURE;
        }
        $failed = 0;
        foreach ($rows as $r) {
            $this->line(sprintf('%s v%d %s %s %d/%d', $r['key'], $r['version'], substr($r['commit'], 0, 12), $r['status'], $r['passed'], $r['total']));
            $failed += $r['status'] === 'pass' ? 0 : 1;
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
