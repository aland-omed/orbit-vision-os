<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Application;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Domain\ProposalRefused;
use App\Modules\Knowledge\Infrastructure\ClientDocument;
use App\Modules\Policy\Domain\OwnerUrls;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\WorkflowRun;

/**
 * Starts W1 `client_onboarding` for one client (p2.onboarding), from the Client detail page or the
 * Director's `run_create`. The run reads the client's extracted documents and fetches the URLs the
 * owner names here (those hosts are allowed for this run only, OwnerUrls). One open onboarding run per
 * client; the same idempotency key returns the same run. Starting needs something to read: at least
 * one extracted document or one URL, so a run is never started on nothing.
 */
final readonly class StartOnboarding
{
    public const DEFINITION = 'client_onboarding';

    public function __construct(private StartWorkflowRun $start, private DatabaseScope $scope) {}

    /**
     * @param  list<string>  $urls
     * @param  list<string>|null  $documentIds  null = every extracted document of the client
     * @return array{run: WorkflowRun, created: bool}
     *
     * @throws ProposalRefused
     * @throws IdempotencyConflict
     */
    public function handle(Client $client, User $user, array $urls, ?array $documentIds, ?string $note, string $key, string $via = 'ui', ?string $turnId = null): array
    {
        $clean = OwnerUrls::clean($urls);
        if ($clean === null) {
            throw new ProposalRefused('invalid_urls', 422, 'Give at most '.OwnerUrls::MAX.' web addresses (http or https, a real host name, no IP addresses).');
        }
        $extracted = ClientDocument::query()->where('client_id', $client->id)->where('status', 'extracted')->orderBy('created_at')->orderBy('id')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        $ids = $documentIds === null ? $extracted : array_values(array_unique(array_map('strtolower', $documentIds)));
        foreach ($ids as $id) {
            if (! in_array($id, $extracted, true)) {
                throw new ProposalRefused('document_unusable', 422, 'Every document must belong to this client and have extracted text.');
            }
        }
        if ($ids === [] && $clean === []) {
            throw new ProposalRefused('nothing_to_onboard', 422, 'Upload and extract at least one document, or give at least one web address, before onboarding.');
        }
        $ids = array_slice($ids, 0, 20);
        // The Director passes a key already namespaced by its turn; a browser key is namespaced here.
        $runKey = $via === 'director' ? $key : 'onboarding:'.hash('sha256', "{$user->id}:{$client->id}:{$key}");
        $trigger = ['kind' => OwnerUrls::TRIGGER_KIND, 'by' => "user:{$user->id}", 'via' => $via, 'urls' => $clean, 'document_ids' => $ids, 'note' => $note];
        if ($turnId !== null) {
            $trigger['turn_id'] = $turnId;
        }

        return $this->scope->runAsOwner(function () use ($client, $user, $trigger, $runKey): array {
            $existing = WorkflowRun::query()->where('idempotency_key', $runKey)->first();
            if ($existing === null) {
                $open = WorkflowRun::query()->where('client_id', $client->id)->where('definition_key', self::DEFINITION)->whereNotIn('status', ['completed', 'cancelled'])->first();
                if ($open !== null) {
                    throw new ProposalRefused('onboarding_running', 409, 'An onboarding run for this client is still open ('.$open->id.').');
                }
            }
            $run = $this->start->handle(self::DEFINITION, $client, $trigger, $runKey, "user:{$user->id}", $user->id);

            return ['run' => $run, 'created' => $existing === null];
        });
    }
}
