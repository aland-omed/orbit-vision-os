<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

/** One deterministic check: pass or fail, a readable summary, and the evidence per locale and size. */
final readonly class CheckResult
{
    public const KEYS = ['logo', 'copy', 'color', 'safe_zone', 'dimensions', 'license', 'facts'];

    /** @param list<array<string, mixed>> $items */
    public function __construct(public string $key, public bool $passed, public string $summary, public array $items) {}

    /** @param list<array<string, mixed>> $items */
    public static function fromItems(string $key, array $items, string $passSummary): self
    {
        $failed = array_values(array_filter($items, fn (array $i): bool => ($i['passed'] ?? false) !== true));
        if ($failed === []) {
            return new self($key, true, $passSummary, $items);
        }
        $first = (string) ($failed[0]['message'] ?? 'failed');
        $more = count($failed) > 1 ? ' (and '.(count($failed) - 1).' more)' : '';

        return new self($key, false, mb_substr($first.$more, 0, 500), $items);
    }

    public static function failed(string $key, string $message): self
    {
        return new self($key, false, mb_substr($message, 0, 500), [['passed' => false, 'message' => $message]]);
    }
}
