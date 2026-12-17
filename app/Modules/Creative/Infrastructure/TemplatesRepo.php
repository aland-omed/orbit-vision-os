<?php

declare(strict_types=1);

namespace App\Modules\Creative\Infrastructure;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Git operations on services/templates-repo (docs/PRINCIPLES.md section 8). Only trusted Laravel code runs them; Codex
 * edits files in a task worktree and never commits. History is only appended to: a merge is `--ff-only`, a
 * rejected task's branch is deleted (it was never part of `main`), nothing is rewritten.
 *
 * Every task works in a worktree `<repo>/.worktrees/<task id>` on branch `task/<task id>`.
 */
final class TemplatesRepo
{
    public const MAIN = 'main';

    public function __construct(private readonly string $path) {}

    public static function fromConfig(): self
    {
        return new self((string) config('orbit.templates.repo_path'));
    }

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return is_dir($this->path.'/.git');
    }

    public function worktreePath(string $taskId): string
    {
        return $this->path.'/.worktrees/'.$taskId;
    }

    public function branch(string $taskId): string
    {
        return 'task/'.$taskId;
    }

    /** The commit `main` points to; the repository must have `main` checked out. */
    public function head(): string
    {
        if (trim($this->git(['symbolic-ref', '--short', 'HEAD'])) !== self::MAIN) {
            throw new RuntimeException('services/templates-repo must have main checked out.');
        }

        return trim($this->git(['rev-parse', 'HEAD']));
    }

    public function isClean(): bool
    {
        return trim($this->git(['status', '--porcelain'])) === '';
    }

    public function fileExistsAt(string $commit, string $path): bool
    {
        return $this->run(['cat-file', '-e', "{$commit}:{$path}"], $this->path)->isSuccessful();
    }

    public function readFileAt(string $commit, string $path): ?string
    {
        $p = $this->run(['show', "{$commit}:{$path}"], $this->path);

        return $p->isSuccessful() ? $p->getOutput() : null;
    }

    public function createWorktree(string $taskId, string $base): string
    {
        $dir = $this->worktreePath($taskId);
        // Worktrees live inside the repository directory; keep them out of its status without touching tracked files.
        $exclude = $this->path.'/.git/info/exclude';
        $current = is_file($exclude) ? (string) file_get_contents($exclude) : '';
        if (! str_contains($current, "\n.worktrees/") && ! str_starts_with($current, '.worktrees/')) {
            File::ensureDirectoryExists(dirname($exclude));
            file_put_contents($exclude, rtrim($current)."\n.worktrees/\n");
        }
        if (is_dir($dir)) {
            if (trim($this->git(['rev-parse', 'HEAD'], $dir)) === $base && trim($this->git(['status', '--porcelain', '-uall'], $dir)) === '') {
                return $dir;
            }
            $this->removeWorktree($taskId);
        }
        File::ensureDirectoryExists($this->path.'/.worktrees');
        $this->git(['worktree', 'prune']);
        $this->git(['worktree', 'add', '-q', '-b', $this->branch($taskId), $dir, $base]);

        return $dir;
    }

    /** @return list<string> repository-relative paths with any change (untracked files included) */
    public function changedPaths(string $worktree): array
    {
        $out = $this->git(['status', '--porcelain', '-z', '-uall'], $worktree);
        $paths = [];
        foreach (explode("\0", $out) as $entry) {
            if (strlen($entry) > 3) {
                $paths[] = substr($entry, 3);
            }
        }

        return $paths;
    }

    /** @param list<string> $paths */
    public function commit(string $worktree, array $paths, string $message, string $name, string $email): string
    {
        $this->git(['add', '-A', '--', ...$paths], $worktree);
        $this->git(['-c', "user.name={$name}", '-c', "user.email={$email}", 'commit', '-q', '-m', $message], $worktree);

        return trim($this->git(['rev-parse', 'HEAD'], $worktree));
    }

    /** @return list<array{status: string, mode: string, path: string}> */
    public function changedFiles(string $base, string $head): array
    {
        $out = $this->git(['diff', '--raw', '-z', '--no-renames', '--no-abbrev', $base, $head]);
        $parts = explode("\0", rtrim($out, "\0"));
        $files = [];
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            // ":100644 100644 <sha> <sha> M"
            $meta = explode(' ', ltrim($parts[$i], ':'));
            $files[] = ['status' => (string) end($meta), 'mode' => (string) ($meta[1] ?? ''), 'path' => $parts[$i + 1]];
        }

        return $files;
    }

    public function blobSize(string $commit, string $path): int
    {
        return (int) trim($this->git(['cat-file', '-s', "{$commit}:{$path}"]));
    }

    public function diff(string $base, string $head, string $pathspec): string
    {
        return $this->git(['diff', '--no-color', '--no-ext-diff', '--no-renames', $base, $head, '--', $pathspec]);
    }

    public function isAncestor(string $ancestor, string $descendant): bool
    {
        return $this->run(['merge-base', '--is-ancestor', $ancestor, $descendant], $this->path)->isSuccessful();
    }

    public function fastForward(string $head): void
    {
        $this->git(['merge', '--ff-only', '-q', $head]);
    }

    public function removeWorktree(string $taskId): void
    {
        $dir = $this->worktreePath($taskId);
        if (is_dir($dir)) {
            $this->run(['worktree', 'remove', '--force', $dir], $this->path);
            File::deleteDirectory($dir);
        }
        $this->run(['worktree', 'prune'], $this->path);
        $this->run(['branch', '-D', $this->branch($taskId)], $this->path);
    }

    /** @param list<string> $args */
    public function git(array $args, ?string $cwd = null): string
    {
        $p = $this->run($args, $cwd ?? $this->path);
        if (! $p->isSuccessful()) {
            throw new RuntimeException('git '.(collect($args)->first(static fn (string $a): bool => ! str_starts_with($a, '-') && ! str_contains($a, '=')) ?? 'command').' failed: '.mb_substr(trim($p->getErrorOutput()), 0, 300));
        }

        return $p->getOutput();
    }

    /** @param list<string> $args */
    private function run(array $args, string $cwd): Process
    {
        $p = new Process(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', '-c', 'core.fsmonitor=false', ...$args], $cwd, [
            'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0', 'GIT_OPTIONAL_LOCKS' => '0',
            'PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir(),
        ]);
        $p->setTimeout(60);
        $p->run();

        return $p;
    }
}
