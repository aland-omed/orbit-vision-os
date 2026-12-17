<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure\Extraction;

use Symfony\Component\Process\Process;

/** Finds and runs local command line tools without a shell. Nothing is fetched or installed. */
final class LocalTool
{
    /** @var list<string> */
    private const DIRS = ['/opt/homebrew/bin', '/usr/local/bin', '/usr/bin'];

    public static function find(string $name, ?string $configured): ?string
    {
        $candidates = [];
        if ($configured !== null && $configured !== '') {
            $candidates[] = $configured;
        }
        // `orbit.knowledge.tool_dirs` null means PATH plus the usual Homebrew and system directories; an array replaces both.
        $configuredDirs = config('orbit.knowledge.tool_dirs');
        $dirs = is_array($configuredDirs) ? array_values(array_filter($configuredDirs, 'is_string')) : [...explode(PATH_SEPARATOR, (string) getenv('PATH')), ...self::DIRS];
        foreach ($dirs as $dir) {
            if ($dir !== '') {
                $candidates[] = rtrim($dir, '/').'/'.$name;
            }
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $command
     * @return array{code: int, out: string, err: string}
     */
    public static function run(array $command, int $timeout = 60): array
    {
        $process = new Process($command, null, ['LC_ALL' => 'en_US.UTF-8'], null, $timeout);
        $process->run();

        return ['code' => (int) $process->getExitCode(), 'out' => $process->getOutput(), 'err' => $process->getErrorOutput()];
    }

    /** First line of `<tool> -v` / `--version` output, for the extractor label. */
    public static function version(string $binary, string $flag): string
    {
        $r = self::run([$binary, $flag], 10);
        $line = trim(strtok($r['out']."\n".$r['err'], "\n") ?: '');

        return $line !== '' ? mb_substr($line, 0, 100) : basename($binary);
    }
}
