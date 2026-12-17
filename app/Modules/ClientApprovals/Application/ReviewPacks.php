<?php

declare(strict_types=1);

namespace App\Modules\ClientApprovals\Application;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\ClientApprovals\Domain\ReviewRefused;
use App\Modules\ClientApprovals\Infrastructure\ReviewPack;
use App\Modules\ClientApprovals\Infrastructure\ReviewPackItem;
use App\Modules\Events\Application\RecordEvent;
use App\Modules\Events\Domain\EventData;
use App\Modules\Events\Domain\EventSource;
use App\Modules\Events\Domain\EventType;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\Lesson;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Workflows\Domain\EventIds;
use Illuminate\Support\Str;

/**
 * The review pack: built by staff from artifacts that passed the internal gate, sent to the client, decided
 * item by item by the client's own viewer. Call inside a transaction with owner scope (MemoryWrites); the
 * caller has already checked who may do what. A decision is final; a rejection or revision also leaves a
 * `suspected` lesson candidate that the owner may approve later.
 */
final readonly class ReviewPacks
{
    /** Artifact kinds a client can meaningfully review. */
    public const KINDS = ['concept', 'script', 'script_package', 'storyboard', 'copy', 'graphic', 'carousel'];

    public function __construct(private RecordEvent $record) {}

    /**
     * @param  list<string>  $artifactIds
     *
     * @throws ReviewRefused
     */
    public function build(string $clientId, User $by, string $title, array $artifactIds): ReviewPack
    {
        $ids = array_values(array_unique(array_map('strtolower', $artifactIds)));
        $artifacts = Artifact::query()->where('client_id', $clientId)->whereIn('id', $ids)->get();
        if ($artifacts->count() !== count($ids)) {
            throw new ReviewRefused('invalid_input', 'An artifact does not exist for this client.');
        }
        foreach ($artifacts as $a) {
            if ($a->status !== 'approved') {
                throw new ReviewRefused('not_reviewable', "\"{$a->title}\" has not passed the internal approval ({$a->status}).");
            }
            if (! in_array($a->kind, self::KINDS, true)) {
                throw new ReviewRefused('not_reviewable', "A {$a->kind} is not something a client reviews.");
            }
        }
        $pack = ReviewPack::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $clientId, 'title' => $title, 'status' => 'draft', 'built_by' => $by->id]);
        foreach ($artifacts as $a) {
            ReviewPackItem::query()->create(['id' => (string) Str::uuid7(), 'client_id' => $clientId, 'pack_id' => $pack->id, 'artifact_id' => $a->id, 'artifact_version' => $a->version, 'status' => 'pending']);
        }

        return $pack->refresh();
    }

    /** @throws ReviewRefused */
    public function send(string $packId): ReviewPack
    {
        $pack = ReviewPack::query()->lockForUpdate()->findOrFail($packId);
        if ($pack->status !== 'draft') {
            throw new ReviewRefused('invalid_state', "This pack is {$pack->status}.", 409);
        }
        $pack->update(['status' => 'sent', 'sent_at' => now()]);

        return $pack->refresh();
    }

    /** @throws ReviewRefused */
    public function decide(string $itemId, User $by, string $decision, ?string $reasonCode, ?string $note): ReviewPackItem
    {
        $item = ReviewPackItem::query()->lockForUpdate()->findOrFail($itemId);
        $pack = ReviewPack::query()->lockForUpdate()->findOrFail($item->pack_id);
        if ($item->status !== 'pending') {
            throw new ReviewRefused('item_decided', 'This item already has a decision.', 409);
        }
        if ($pack->status !== 'sent') {
            throw new ReviewRefused('invalid_state', 'This pack is not open for decisions.', 409);
        }
        $status = ['approve' => 'approved', 'reject' => 'rejected', 'revise' => 'revise_requested'][$decision];
        $item->update(['status' => $status, 'reason_code' => $reasonCode, 'note' => $note, 'decided_by' => $by->id, 'decided_at' => now()]);
        $open = ReviewPackItem::query()->where('pack_id', $pack->id)->where('status', 'pending')->exists();
        if (! $open) {
            $pack->update(['status' => 'decided']);
        }
        if ($status !== 'approved') {
            $artifact = Artifact::query()->find($item->artifact_id);
            Lesson::query()->create([
                'id' => (string) Str::uuid7(), 'client_id' => $item->client_id,
                'title' => mb_substr('Client '.($status === 'rejected' ? 'rejected' : 'asked to revise').': '.str_replace('_', ' ', (string) $reasonCode).($artifact instanceof Artifact ? " ({$artifact->kind})" : ''), 0, 200),
                'body' => (string) $note, 'kind' => 'avoid', 'source_ref' => "review_pack_item:{$item->id}", 'status' => 'suspected', 'created_by' => $by->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->record->handle(new EventData(
            type: EventType::ClientReviewDecided, actor: 'user:'.$by->id, summary: "Client {$status}: ".mb_substr($pack->title, 0, 120), source: EventSource::Laravel,
            payload: ['pack_id' => $pack->id, 'item_id' => $item->id, 'artifact_id' => $item->artifact_id, 'artifact_version' => $item->artifact_version, 'decision' => $status, 'reason_code' => $reasonCode, 'pack_status' => $open ? 'sent' : 'decided'],
            clientId: ClientId::fromString($item->client_id), id: EventIds::for("review-item:{$item->id}", 'decided'),
        ));

        return $item->refresh();
    }
}
