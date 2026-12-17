<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Knowledge\Domain\ProposalRefused;
use App\Modules\Knowledge\Infrastructure\BrandKit;
use App\Modules\Knowledge\Infrastructure\ClientDocument;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Policy\Domain\CapabilityClaims;
use App\Modules\Research\Infrastructure\ResearchSource;
use App\Modules\Workflows\Domain\StepStatus;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * `knowledge_propose_fact` and `knowledge_propose_brand_kit` (p2.onboarding, docs/API-CONTRACTS.md
 * section B). A role step proposes; it never approves. Every proposal is born `suspected` (facts)
 * or `draft` (kits) and carries the run and step that proposed it, so the owner can review them
 * together. A fact must cite a source this client really has: an extracted document of the client,
 * or a page this run fetched (`research_sources`); its `checked_at` is read from that source, never
 * from the model (rule 6). Runs under the token's client scope (RLS), inside MemoryWrites'
 * idempotency, which makes a repeated call with the same key and body return the first answer.
 */
final readonly class ProposeFromStep
{
    /** Facts one step may propose. */
    public const MAX_FACTS_PER_STEP = 80;

    public function __construct(private ClientMemory $memory, private MemoryWrites $writes) {}

    /**
     * @param  array{subject: string, attribute: string, value: mixed, locale: string, source: array{kind: string, id: string}, locator?: string|null}  $input
     * @return array{data: array<string, mixed>, created: bool}
     *
     * @throws ProposalRefused
     */
    public function fact(CapabilityClaims $claims, array $input, string $key): array
    {
        [$step, $run, $client] = $this->context($claims);
        [$ref, $checkedAt] = $this->source($input['source']['kind'], strtolower($input['source']['id']), $client, $run->id, $input['locator'] ?? null);
        $createdBy = $this->owner($run);
        $normalized = $input;
        $normalized['source_ref'] = $ref;

        return $this->writes->run($client, "step:{$step->id}", 'fact:propose', $key, $normalized, function () use ($client, $step, $run, $input, $ref, $checkedAt, $createdBy): array {
            $existing = ClientFact::query()->where('client_id', $client)->where('subject', $input['subject'])->where('attribute', $input['attribute'])
                ->where('source_ref', $ref)->where('status', '<>', 'rejected')->orderBy('id')->get()
                ->first(fn (ClientFact $f): bool => $f->getAttribute('value') == $input['value']);
            if ($existing !== null) {
                return ['fact' => $existing->toArray(), 'duplicate' => true];
            }
            if (ClientFact::query()->where('proposed_step_id', $step->id)->count() >= self::MAX_FACTS_PER_STEP) {
                throw new ProposalRefused('proposal_limit', 409, 'A step may propose at most '.self::MAX_FACTS_PER_STEP.' facts.');
            }
            $fact = $this->memory->version($client, $createdBy, 'fact', [
                'subject' => $input['subject'], 'attribute' => $input['attribute'], 'value' => $input['value'], 'locale' => $input['locale'],
                'source_ref' => $ref, 'checked_at' => $checkedAt, 'status' => 'suspected', 'proposed_run_id' => $run->id, 'proposed_step_id' => $step->id,
            ]);

            return ['fact' => $fact, 'duplicate' => false];
        });
    }

    /**
     * @param  array{colors: array<string, string>, typography: array<string, string>, tone: string, restrictions: list<string>, disclaimers: list<string>, languages: list<string>}  $input
     * @return array{data: array<string, mixed>, created: bool}
     *
     * @throws ProposalRefused
     */
    public function brandKit(CapabilityClaims $claims, array $input, string $key): array
    {
        [$step, $run, $client] = $this->context($claims);
        $createdBy = $this->owner($run);

        return $this->writes->run($client, "step:{$step->id}", 'brand_kit:propose', $key, $input, function () use ($client, $step, $run, $input, $createdBy): array {
            // A revised proposal in the same run becomes the next version of the first one.
            $previous = BrandKit::query()->where('client_id', $client)->where('proposed_run_id', $run->id)->orderByDesc('version')->first();
            if ($previous !== null && $previous->getAttribute('status') !== 'draft') {
                throw new ProposalRefused('brand_kit_decided', 409, 'The brand kit proposed in this run is already decided; propose again from a new run.');
            }
            $kit = $this->memory->version($client, $createdBy, 'brand_kit', $input + [
                'logo_asset_ids' => [], 'status' => 'draft', 'proposed_run_id' => $run->id, 'proposed_step_id' => $step->id,
                'parent_id' => $previous?->getKey(),
            ]);

            return ['brand_kit' => $kit];
        });
    }

    /** @return array{0: RunStep, 1: WorkflowRun, 2: string} */
    private function context(CapabilityClaims $claims): array
    {
        if ($claims->stepId === null || $claims->runId === null || $claims->clientId === null) {
            throw new ProposalRefused('forbidden', 403, 'Proposals are made by role steps of one client only.');
        }
        $step = RunStep::query()->find($claims->stepId);
        $run = WorkflowRun::query()->find($claims->runId);
        if (! $step instanceof RunStep || ! $run instanceof WorkflowRun || $step->stepStatus() !== StepStatus::Running) {
            throw new ProposalRefused('step_not_running', 409, 'The step is not running.');
        }

        return [$step, $run, $claims->clientId->value];
    }

    private function owner(WorkflowRun $run): string
    {
        $by = $run->created_by;
        if (! is_string($by) || $by === '') {
            throw new ProposalRefused('forbidden', 403, 'Proposals need a run started by a person; this run has none.');
        }

        return $by;
    }

    /** @return array{0: string, 1: CarbonImmutable} the stored `source_ref` and the source's own timestamp */
    private function source(string $kind, string $id, string $client, string $runId, ?string $locator): array
    {
        $suffix = $locator === null || $locator === '' ? '' : '#'.mb_substr($locator, 0, 100);
        if ($kind === 'document') {
            $doc = ClientDocument::query()->where('client_id', $client)->find($id);
            if (! $doc instanceof ClientDocument || $doc->getAttribute('status') !== 'extracted') {
                throw new ProposalRefused('source_unknown', 422, 'The document is not an extracted document of this client.');
            }

            $at = $doc->getAttribute('updated_at');

            return ["document:{$id}{$suffix}", $at instanceof DateTimeInterface ? CarbonImmutable::instance($at) : CarbonImmutable::now()];
        }
        if ($kind === 'source') {
            $source = ResearchSource::query()->where('client_id', $client)->where('run_id', $runId)->find($id);
            if (! $source instanceof ResearchSource) {
                throw new ProposalRefused('source_unknown', 422, 'The source was not fetched in this run.');
            }

            return ["source:{$id}{$suffix}", $source->fetched_at];
        }
        throw new ProposalRefused('source_unknown', 422, 'The source kind must be document or source.');
    }
}
