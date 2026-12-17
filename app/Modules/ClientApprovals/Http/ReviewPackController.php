<?php

declare(strict_types=1);

namespace App\Modules\ClientApprovals\Http;

use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\ClientApprovals\Application\ReviewPacks;
use App\Modules\ClientApprovals\Domain\ReviewRefused;
use App\Modules\ClientApprovals\Infrastructure\ReviewPack;
use App\Modules\ClientApprovals\Infrastructure\ReviewPackItem;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Clients\Infrastructure\ClientMember;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Review packs (docs/API-CONTRACTS.md "Phase 4 client approvals"). Staff build and send them under
 * `/clients/{client}`; a client viewer reads and decides them under `/portal`, inside their own client's row scope.
 */
final readonly class ReviewPackController
{
    public function __construct(private MemoryWrites $writes, private ReviewPacks $packs, private DatabaseScope $scope) {}

    public function build(Request $request, string $client): JsonResponse
    {
        $this->staff($client);
        $data = $request->validate(['title' => ['required', 'string', 'min:1', 'max:200'], 'artifact_ids' => ['required', 'array', 'min:1', 'max:20'], 'artifact_ids.*' => ['uuid']]);
        $client = strtolower($client);
        $user = $this->user($request);

        return $this->write($request, $client, $user, 'review-pack:build', $data, fn (): array => ['pack' => $this->present($this->packs->build($client, $user, trim($data['title']), $data['artifact_ids']))], 201);
    }

    public function send(Request $request, string $client, string $pack): JsonResponse
    {
        $this->staff($client);
        $client = strtolower($client);
        $pack = strtolower($pack);
        $found = ReviewPack::query()->where('client_id', $client)->find($pack);
        if (! $found instanceof ReviewPack) {
            return ApiResponse::error('not_found', 'Review pack not found.', 404);
        }

        return $this->write($request, $client, $this->user($request), 'review-pack:send:'.$pack, [], fn (): array => ['pack' => $this->present($this->packs->send($pack))], 200);
    }

    public function index(Request $request, string $client): JsonResponse
    {
        $this->staff($client);

        return ApiResponse::ok(['packs' => ReviewPack::query()->where('client_id', strtolower($client))->orderByDesc('created_at')->limit(50)->get()->map(fn (ReviewPack $p): array => $this->present($p))->all()]);
    }

    public function portal(Request $request): JsonResponse
    {
        $this->viewer($request);
        $packs = ReviewPack::query()->whereIn('status', ['sent', 'decided'])->orderByDesc('sent_at')->limit(50)->get();

        return ApiResponse::ok(['packs' => $packs->map(fn (ReviewPack $p): array => $this->present($p, true))->all()]);
    }

    public function decide(Request $request, string $item): JsonResponse
    {
        $user = $this->viewer($request);
        if (! $this->mayApprove($user, null)) {
            return ApiResponse::error('forbidden', 'Your account may read this pack but not decide on it.', 403);
        }
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject', 'revise'])],
            'reason_code' => ['nullable', Rule::in(['off_brief', 'wrong_angle', 'factually_wrong', 'weak_evidence', 'off_brand', 'wrong_timing', 'cultural_fit', 'not_needed', 'other'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $note = isset($data['note']) ? trim($data['note']) : null;
        if ($data['decision'] !== 'approve' && (($data['reason_code'] ?? null) === null || $note === null || $note === '')) {
            return ApiResponse::error('validation_failed', 'A rejection or a revision request needs a reason_code and a note.', 422, ['fields' => ['reason_code' => ['required'], 'note' => ['required']]]);
        }
        if ($data['decision'] === 'approve') {
            $data['reason_code'] = null;
            $note = $note === '' ? null : $note;
        }
        // Under the viewer's own client scope (RLS): another client's item does not exist for them.
        $found = ReviewPackItem::query()->find(strtolower($item));
        if (! $found instanceof ReviewPackItem) {
            return ApiResponse::error('not_found', 'Review item not found.', 404);
        }
        // The approving membership must be for this item's client, not any client the viewer belongs to.
        if (! $this->mayApprove($user, (string) $found->getAttribute('client_id'))) {
            return ApiResponse::error('forbidden', 'Your account may read this pack but not decide on it.', 403);
        }

        return $this->write($request, $found->client_id, $user, 'review-item:decide:'.$found->id, $data + ['note' => $note],
            fn (): array => ['item' => $this->presentItem($this->packs->decide($found->id, $user, $data['decision'], $data['reason_code'] ?? null, $note), true)], 200);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(): array<string, mixed>  $work
     */
    private function write(Request $request, string $client, User $user, string $operation, array $input, Closure $work, int $createdStatus): JsonResponse
    {
        try {
            $result = $this->writes->run($client, 'user:'.$user->id, $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        } catch (ReviewRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? $createdStatus : 200);
    }

    /** @return array<string, mixed> */
    private function present(ReviewPack $p, bool $withItems = false): array
    {
        $items = ReviewPackItem::query()->where('pack_id', $p->id)->orderBy('created_at')->orderBy('id')->get();

        return ['id' => $p->id, 'client_id' => $p->client_id, 'title' => $p->title, 'status' => $p->status, 'items' => $items->map(fn (ReviewPackItem $i): array => $this->presentItem($i, $withItems))->all()];
    }

    /** @return array<string, mixed> */
    private function presentItem(ReviewPackItem $i, bool $preview): array
    {
        $artifact = Artifact::query()->find($i->artifact_id);
        $out = ['id' => $i->id, 'pack_id' => $i->pack_id, 'artifact_id' => $i->artifact_id, 'kind' => $artifact?->kind, 'title' => $artifact?->title, 'version' => $i->artifact_version, 'status' => $i->status,
            'reason_code' => $i->reason_code, 'note' => $i->note];
        if ($preview && $artifact instanceof Artifact) {
            $out['preview'] = self::preview($artifact->content);
        }

        return $out;
    }

    /**
     * Only plain top-level texts a client can read; nothing else of the artifact leaves.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, string>
     */
    private static function preview(array $content): array
    {
        $out = [];
        foreach (['headline', 'hook', 'caption', 'call_to_action', 'summary', 'big_idea'] as $key) {
            if (is_string($content[$key] ?? null)) {
                $out[$key] = mb_substr($content[$key], 0, 400);
            }
        }

        return $out;
    }

    private function staff(string $client): void
    {
        Gate::authorize('view', Client::query()->findOrFail($client));
        Gate::authorize(Permission::ViewOffice->value);
        Gate::authorize(Permission::ManageClients->value);
    }

    /** A decision is only the client's: staff, including the owner, get 403. */
    private function viewer(Request $request): User
    {
        $user = $this->user($request);
        if ($user->role_rbac !== Role::ClientViewer) {
            abort(403, 'Only the client decides on a review pack.');
        }
        Gate::authorize(Permission::ApproveCreative->value);

        return $user;
    }

    /**
     * Whether this viewer's membership carries `can_approve` (reading is open to every member),
     * for the given client, or for any client when none is given yet (the early check).
     */
    private function mayApprove(User $user, ?string $clientId): bool
    {
        return $this->scope->runAsOwner(fn (): bool => ClientMember::query()->where('user_id', $user->id)->where('can_approve', true)
            ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))->exists());
    }

    private function user(Request $request): User
    {
        $u = $request->user();
        assert($u instanceof User);

        return $u;
    }
}
