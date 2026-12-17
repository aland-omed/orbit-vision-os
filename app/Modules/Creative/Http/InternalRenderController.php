<?php

declare(strict_types=1);

namespace App\Modules\Creative\Http;

use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Application\RenderDesign;
use App\Modules\Creative\Domain\DesignSpecRefused;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Policy\Http\AuthenticateCapabilityToken;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** `render_compose` / `render_preview` support endpoints (scope `render:use`, docs/API-CONTRACTS.md "Phase 3 designer"). */
final class InternalRenderController
{
    public function compose(Request $request, RenderDesign $render): JsonResponse
    {
        return $this->run($request, $render, 'compose');
    }

    public function preview(Request $request, RenderDesign $render): JsonResponse
    {
        return $this->run($request, $render, 'preview');
    }

    private function run(Request $request, RenderDesign $render, string $mode): JsonResponse
    {
        $data = $request->validate([
            'artifact_id' => ['required', 'uuid'],
            'locale' => ['nullable', 'in:ckb,ar,en'],
            'size' => ['nullable', 'regex:/^[0-9]{2,4}x[0-9]{2,4}$/'],
        ]);
        $key = (string) $request->header('Idempotency-Key');
        if (strlen($key) < 8 || strlen($key) > 200) {
            return ApiResponse::error('invalid_input', 'An Idempotency-Key header of 8 to 200 characters is required.', 422);
        }
        $claims = AuthenticateCapabilityToken::claims($request);
        try {
            $r = $render->handle($claims, ['artifact_id' => $data['artifact_id'], 'mode' => $mode, 'locale' => $data['locale'] ?? null, 'size' => $data['size'] ?? null, 'idempotency_key' => "{$claims->stepId}:{$key}"]);
        } catch (DesignSpecRefused $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        } catch (IdempotencyConflict) {
            return ApiResponse::error('idempotency_conflict', 'This Idempotency-Key was used for a different render.', 409);
        }

        return ApiResponse::ok($r);
    }

    /**
     * The bytes of one logo, product or generated image for the render service. No bearer token (the render service holds
     * no client credentials): the short-lived signed URL is the capability, issued by RenderDesign for one asset and step.
     */
    public function asset(Request $request, string $asset, DatabaseScope $scope): Response|JsonResponse
    {
        $row = $scope->runAsOwner(fn (): ?ClientAsset => ClientAsset::query()->find(strtolower($asset)));
        if (! $row instanceof ClientAsset || ! in_array($row->getAttribute('kind'), ['image', 'generated_image'], true)
            || ! in_array($row->getAttribute('mime'), ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return ApiResponse::error('asset_not_found', 'Asset not found.', 404);
        }
        $bytes = Storage::disk('local')->get((string) $row->getAttribute('storage_key'));
        if (! is_string($bytes) || hash('sha256', $bytes) !== $row->getAttribute('sha256')) {
            return ApiResponse::error('asset_unavailable', 'The asset file is missing or does not match its hash.', 410);
        }
        Log::info('render asset served', ['asset_id' => $row->getKey(), 'client_id' => $row->getAttribute('client_id'), 'step_id' => (string) $request->query('step')]);

        return new Response($bytes, 200, ['Content-Type' => (string) $row->getAttribute('mime'), 'X-Content-SHA256' => (string) $row->getAttribute('sha256'), 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
