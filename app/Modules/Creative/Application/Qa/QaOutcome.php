<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

/** The result of QA over everything a graphic or carousel shows: `pass`, `fail` (findings) or `error` (could not run). */
final readonly class QaOutcome
{
    /** @param list<SpecQaReport> $reports */
    public function __construct(public string $status, public array $reports, public ?string $error = null) {}

    public function passed(): bool
    {
        return $this->status === 'pass';
    }

    /** The readable findings for a revision note, one line per failed check and spec. */
    public function findingsText(): string
    {
        $lines = [];
        foreach ($this->reports as $r) {
            foreach ($r->failures() as $c) {
                $lines[] = "- {$c->key} (design spec ".($r->title !== '' ? $r->title : $r->artifactId)."): {$c->summary}";
            }
        }

        return $lines === [] ? ($this->error ?? '') : "Automatic QA failed before the owner saw this graphic. Fix these and compose again:\n".implode("\n", $lines);
    }

    /** @return list<array{check_key: string, artifact_id: string, summary: string}> */
    public function failures(): array
    {
        $out = [];
        foreach ($this->reports as $r) {
            foreach ($r->failures() as $c) {
                $out[] = ['check_key' => $c->key, 'artifact_id' => $r->artifactId, 'summary' => $c->summary];
            }
        }

        return $out;
    }
}
