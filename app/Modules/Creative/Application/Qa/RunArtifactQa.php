<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Creative\Infrastructure\DesignSpec;

/**
 * QA for an artifact: a `design_spec` is checked itself, a `graphic` or `carousel` through every design spec it names.
 * One failing check anywhere is a fail; a measurement that could not be taken is `error`, never a pass.
 */
final readonly class RunArtifactQa
{
    public function __construct(private RunSpecQa $spec) {}

    public function handle(Artifact $artifact): QaOutcome
    {
        $ids = match ($artifact->kind) {
            'design_spec' => [$artifact->id],
            'graphic', 'carousel' => array_values(array_map('strval', (array) ($artifact->content['design_spec_artifact_ids'] ?? []))),
            default => [],
        };
        if ($ids === []) {
            return new QaOutcome('error', [], "QA applies to design specs, graphics and carousels, not to a {$artifact->kind}.");
        }
        $reports = [];
        $error = null;
        foreach ($ids as $id) {
            $spec = DesignSpec::query()->where('artifact_id', strtolower($id))->first();
            $art = $spec === null ? null : Artifact::query()->find($spec->artifact_id);
            if (! $spec instanceof DesignSpec || ! $art instanceof Artifact) {
                $error = "Design spec {$id} does not exist.";

                continue;
            }
            try {
                $reports[] = $this->spec->handle($spec, (string) $art->title.' v'.$art->version);
            } catch (QaUnavailable $e) {
                $error = $e->getMessage();
            }
        }
        if ($error !== null) {
            return new QaOutcome('error', $reports, $error);
        }

        foreach ($reports as $r) {
            if (! $r->passed()) {
                return new QaOutcome('fail', $reports);
            }
        }

        return new QaOutcome('pass', $reports);
    }
}
