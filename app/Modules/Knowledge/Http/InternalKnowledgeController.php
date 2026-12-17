<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Http;

use App\Modules\Director\Application\DirectorCards;
use App\Modules\Director\Application\DirectorToolContext;
use App\Modules\Director\Domain\TurnRefused;
use App\Modules\Director\Http\DirectorController;
use App\Modules\Knowledge\Application\SearchKnowledge;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * `POST /internal/v1/knowledge/search` (`knowledge:read`), the `knowledge_search` tool of every role
 * and the Director (docs/API-CONTRACTS.md section B). The capability middleware set the token's
 * database scope, so RLS limits every hit to what the token may see. A Director turn token also
 * gets a `sources` card; step tokens get none.
 */
final class InternalKnowledgeController
{
    public function __construct(private DirectorCards $cards) {}

    public function search(Request $request, SearchKnowledge $search): JsonResponse
    {
        $data = $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:500'],
            'k' => ['nullable', 'integer', 'min:1', 'max:20'],
            'filters' => ['nullable', 'array:client_id,kinds,include_stale'],
            'filters.include_stale' => ['nullable', 'boolean'],
            'filters.client_id' => ['nullable', 'uuid'],
            'filters.kinds' => ['nullable', 'array', 'min:1', 'max:3'],
            'filters.kinds.*' => ['string', 'distinct', Rule::in(SearchKnowledge::KINDS)],
        ]);
        $claims = AuthenticateCapabilityToken::claims($request);
        $filterClient = $data['filters']['client_id'] ?? null;
        if (is_string($filterClient) && $claims->clientId !== null && ! $claims->clientId->equals(ClientId::fromString($filterClient))) {
            return ApiResponse::error('client_isolation', 'client_id is outside this token\'s client.', 403);
        }
        /** @var list<string> $kinds */
        $kinds = array_values($data['filters']['kinds'] ?? SearchKnowledge::KINDS);

        try {
            $context = DirectorToolContext::optional($claims);
        } catch (TurnRefused $e) {
            return DirectorController::refused($e);
        }
        $result = $search->handle((string) $data['query'], $kinds, (int) ($data['k'] ?? 5), is_string($filterClient) ? $filterClient : null, ($data['filters']['include_stale'] ?? false) === true);
        if ($context !== null) {
            $result['card'] = $this->cards->issue($context->user->id, $context->turn->id, 'knowledge_search', 'sources', [
                'refs' => array_slice(array_map(fn (array $h): array => $h['kind'] === 'occasion'
                    ? ['kind' => 'url', 'ref' => mb_substr((string) $h['fields']['source_url'], 0, 500), 'label' => mb_substr((string) $h['fields']['name'], 0, 200), 'fetched_at' => $h['fields']['checked_at']]
                    : ($h['kind'] === 'fact' ? ['kind' => 'fact', 'ref' => (string) $h['id'], 'label' => mb_substr((string) $h['fields']['subject'].': '.(string) $h['fields']['attribute'], 0, 200), 'fetched_at' => $h['fields']['checked_at']] : ['kind' => 'client_profile', 'ref' => (string) $h['id'], 'label' => mb_substr((string) $h['fields']['name'], 0, 200), 'fetched_at' => null]), $result['hits']), 0, 20),
                'stub' => true,
                'note' => SearchKnowledge::NOTE,
            ]);
        }

        return ApiResponse::ok($result);
    }
}
