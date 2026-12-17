<?php

declare(strict_types=1);

namespace App\Modules\Publishing\Http;

use App\Modules\Integrations\Infrastructure\ConnectedAccount;
use App\Modules\Publishing\Application\PublicationPresenter;
use App\Modules\Publishing\Application\SchedulePublication;
use App\Modules\Publishing\Infrastructure\Publication;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ClientWrites;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner-only publication reads and scheduling (docs/API-CONTRACTS.md, "Phase 6"). */
final readonly class PublicationController
{
    public function __construct(private ClientWrites $http, private SchedulePublication $schedule, private PublicationPresenter $presenter) {}

    public function index(string $client): JsonResponse
    {
        $this->http->authorize($client);
        $rows = Publication::query()->where('client_id', strtolower($client))->orderByDesc('scheduled_for')->limit(200)->get();
        $accounts = ConnectedAccount::query()->where('client_id', strtolower($client))->get()->keyBy('id');

        return ApiResponse::ok(['publications' => $rows->map(fn (Publication $p): array => $this->presenter->present($p, $accounts->get($p->account_id)))->all()]);
    }

    public function store(Request $request, string $client): JsonResponse
    {
        $this->http->authorize($client, true);
        $data = $request->validate([
            'artifact_id' => ['required', 'uuid'], 'account_id' => ['required', 'uuid'],
            'format' => ['required', 'string', 'in:image,carousel,reel,story,photo,text,video'],
            'caption' => ['required', 'string', 'max:2200'],
            'media' => ['present', 'array', 'max:10'], 'media.*.url' => ['required', 'url:https', 'max:2000'], 'media.*.kind' => ['required', 'in:image,video'],
            'scheduled_for' => ['required', 'date'], 'work_item_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $client = strtolower($client);
        $user = (string) $request->user()?->getAuthIdentifier();

        return $this->http->write($request, $client, 'publication:create', $data, function () use ($client, $user, $data): array {
            $p = $this->schedule->handle(
                $client, $user, strtolower($data['artifact_id']), strtolower($data['account_id']), $data['format'], $data['caption'],
                array_values(array_map(fn (array $m): array => ['url' => $m['url'], 'kind' => $m['kind']], $data['media'])),
                CarbonImmutable::parse($data['scheduled_for']), isset($data['work_item_id']) ? strtolower($data['work_item_id']) : null,
            );

            return ['publication' => $this->presenter->present($p, ConnectedAccount::query()->find($p->account_id))];
        });
    }
}
