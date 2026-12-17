<?php

declare(strict_types=1);

namespace App\Modules\Lessons\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Lessons\Application\DecideLessonCandidate;
use App\Modules\Lessons\Application\GenerateLessonCandidates;
use App\Modules\Lessons\Application\LessonPatterns;
use App\Modules\Lessons\Infrastructure\LessonCandidate;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\IntelWrites;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Lesson candidates, the owner's decision and feedback patterns (docs/API-CONTRACTS.md "Lessons"). */
final readonly class LessonCandidateController
{
    public function __construct(private GenerateLessonCandidates $generate, private DecideLessonCandidate $decide, private LessonPatterns $patterns, private IntelWrites $writes) {}

    public function index(Request $request, string $client): JsonResponse
    {
        $this->authorize($client);
        $data = $request->validate(['status' => ['nullable', Rule::in(['candidate', 'accepted', 'rejected'])]]);
        $query = LessonCandidate::query()->where('client_id', strtolower($client))->orderByDesc('confidence')->orderBy('id');
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }

        return ApiResponse::ok(['candidates' => array_values($query->limit(200)->get()->map(fn (LessonCandidate $c): array => $c->present())->all())]);
    }

    public function generate(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        IntelWrites::known($request, []);
        $client = strtolower($client);
        $locale = IntelWrites::locale($request);

        return $this->writes->write($request, $client, 'lessons:generate', [], fn (): array => $this->generate->handle($client, $locale), 200);
    }

    public function accept(Request $request, string $client, string $id): JsonResponse
    {
        $this->authorize($client, true);
        IntelWrites::known($request, ['title', 'body', 'kind']);
        $data = $request->validate(['title' => ['sometimes', 'string', 'min:1', 'max:200'], 'body' => ['sometimes', 'string', 'min:1', 'max:4000'], 'kind' => ['sometimes', Rule::in(['do', 'avoid', 'observation'])]]);
        [$client, $id] = [strtolower($client), strtolower($id)];
        $userId = (string) $request->user()?->getAuthIdentifier();

        return $this->writes->write($request, $client, 'lessons:accept:'.$id, $data, function () use ($client, $id, $userId, $data): array {
            $r = $this->decide->accept($client, $id, $userId, $data, CarbonImmutable::now());

            return ['candidate' => $r['candidate']->present(), 'lesson_id' => $r['lesson_id']];
        }, 200);
    }

    public function reject(Request $request, string $client, string $id): JsonResponse
    {
        $this->authorize($client, true);
        IntelWrites::known($request, ['note']);
        $data = $request->validate(['note' => ['required', 'string', 'min:1', 'max:2000']]);
        [$client, $id] = [strtolower($client), strtolower($id)];
        $userId = (string) $request->user()?->getAuthIdentifier();

        return $this->writes->write($request, $client, 'lessons:reject:'.$id, $data, fn (): array => ['candidate' => $this->decide->reject($client, $id, $userId, $data['note'], CarbonImmutable::now())->present()], 200);
    }

    public function patterns(string $client): JsonResponse
    {
        $this->authorize($client);

        return ApiResponse::ok($this->patterns->for(strtolower($client)));
    }

    private function authorize(string $client, bool $write = false): void
    {
        Gate::authorize('view', Client::query()->findOrFail($client));
        Gate::authorize('control-ai');
        if ($write) {
            Gate::authorize('manage-clients');
        }
    }
}
