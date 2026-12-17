<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Http;

use App\Modules\Approvals\Application\DecideExternalApproval;
use App\Modules\Approvals\Infrastructure\ExternalApproval;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** `POST /api/v1/approvals/external/{approval}`: the owner decides a publish, ad change or report approval. */
final readonly class ExternalApprovalController
{
    public function __construct(private ClientWrites $http, private DecideExternalApproval $decide) {}

    public function decide(Request $request, string $approval): JsonResponse
    {
        Gate::authorize('approve-publish-ads');
        $row = ExternalApproval::query()->find(strtolower($approval));
        if (! $row instanceof ExternalApproval) {
            return ApiResponse::error('not_found', 'Not found.', 404);
        }
        $this->http->authorize($row->client_id, true);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $user = (string) $request->user()?->getAuthIdentifier();

        return $this->http->write($request, $row->client_id, 'external-approval:'.$row->id, $data, function () use ($row, $data, $user): array {
            $decided = $this->decide->handle($row->id, $user, $data['decision'] === 'approve', $data['note'] ?? null);

            return ['approval' => ['id' => $decided->id, 'kind' => $decided->kind, 'subject_type' => $decided->subject_type, 'subject_id' => $decided->subject_id, 'status' => $decided->status, 'decided_at' => $decided->decided_at?->toIso8601String()]];
        }, 200);
    }
}
