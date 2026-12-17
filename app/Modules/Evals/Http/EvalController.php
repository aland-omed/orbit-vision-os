<?php

declare(strict_types=1);

namespace App\Modules\Evals\Http;

use App\Modules\Evals\Application\BuildEvalDataset;
use App\Modules\Evals\Application\EvalReports;
use App\Modules\Evals\Application\RunEval;
use App\Modules\Evals\Infrastructure\FakeReplayExecutor;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\IntelWrites;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Dataset, runs, prompt version comparison and reliability (docs/API-CONTRACTS.md "Evals"). */
final readonly class EvalController
{
    public function __construct(private BuildEvalDataset $dataset, private RunEval $run, private EvalReports $reports, private IntelWrites $writes) {}

    public function dataset(): JsonResponse
    {
        Gate::authorize('control-ai');

        return ApiResponse::ok(['counts' => $this->dataset->counts()]);
    }

    public function build(Request $request): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, ['role']);
        $data = $request->validate(['role' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{0,63}$/']]);

        return $this->writes->write($request, null, 'evals:dataset', $data, fn (): array => $this->dataset->handle($data['role'] ?? null), 200);
    }

    public function start(Request $request): JsonResponse
    {
        Gate::authorize('manage-clients');
        IntelWrites::known($request, ['role', 'executor', 'judge']);
        $data = $request->validate(['role' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,63}$/'], 'executor' => ['required', Rule::in(['fake', 'agent'])], 'judge' => ['required', Rule::in(['none', 'reviewer'])]]);
        $locale = IntelWrites::locale($request);
        if ($data['executor'] === 'agent') {
            return ApiResponse::error('not_available', (string) __('intel.evals.not_available_agent', [], $locale), 409);
        }
        if ($data['judge'] === 'reviewer') {
            return ApiResponse::error('not_available', (string) __('intel.evals.not_available_judge', [], $locale), 409);
        }
        $userId = (string) $request->user()?->getAuthIdentifier();

        return $this->writes->write($request, null, 'evals:run', $data, function () use ($data, $userId): array {
            $r = $this->run->handle($data['role'], new FakeReplayExecutor, null, $userId, CarbonImmutable::now());

            return ['run' => $r['run'], 'created' => $r['created']];
        }, 201);
    }

    public function runs(Request $request): JsonResponse
    {
        Gate::authorize('control-ai');
        $data = $request->validate(['role' => ['nullable', 'string', 'max:64']]);

        return ApiResponse::ok(['runs' => $this->reports->runs($data['role'] ?? null)]);
    }

    public function compare(Request $request): JsonResponse
    {
        Gate::authorize('control-ai');
        $data = $request->validate(['role' => ['required', 'string', 'max:64']]);

        return ApiResponse::ok($this->reports->compare($data['role']));
    }

    public function reliability(Request $request): JsonResponse
    {
        Gate::authorize('control-ai');
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after:from']]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : CarbonImmutable::now();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(30);

        return ApiResponse::ok(['from' => $from->utc()->toIso8601ZuluString(), 'to' => $to->utc()->toIso8601ZuluString(), 'roles' => $this->reports->reliability($from, $to)]);
    }
}
