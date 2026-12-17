<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Http;

use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Costs\Domain\IdempotencyConflict;
use App\Modules\Creative\Domain\RasterUpload;
use App\Modules\Knowledge\Application\ClientMemory;
use App\Modules\Knowledge\Application\MemoryWrites;
use App\Modules\Knowledge\Infrastructure\ClientAsset;
use App\Modules\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final readonly class ClientMemoryController
{
    public function __construct(private ClientMemory $memory, private MemoryWrites $writes) {}

    public function show(string $client): JsonResponse
    {
        $this->authorize($client);

        return ApiResponse::ok($this->memory->overview(strtolower($client)));
    }

    public function fact(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['subject', 'attribute', 'value', 'locale', 'source_ref', 'checked_at', 'valid_from', 'valid_to', 'parent_id']);
        $data = $request->validate(['subject' => ['required', 'string', 'max:160'], 'attribute' => ['required', 'string', 'max:100'],
            'value' => ['required'], 'locale' => ['required', Rule::in(['en', 'ckb', 'ar'])], 'source_ref' => ['required', 'string', 'max:2000'],
            'checked_at' => ['required', 'date', 'before_or_equal:now'], 'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date'], 'parent_id' => ['nullable', 'uuid']]);
        if (isset($data['valid_from'], $data['valid_to']) && ! CarbonImmutable::parse($data['valid_to'])->greaterThan(CarbonImmutable::parse($data['valid_from']))) {
            throw ValidationException::withMessages(['valid_to' => 'Validity end must follow its start.']);
        }
        if (strlen(json_encode($data['value'], JSON_THROW_ON_ERROR)) > 20000) {
            throw ValidationException::withMessages(['value' => 'Fact values may contain at most 20 KB.']);
        }
        if ($data['attribute'] === 'price') {
            $request->validate(['value' => ['required', 'array:amount,currency'], 'value.amount' => ['required', 'regex:/^\d+(\.\d{1,6})?$/'], 'value.currency' => ['required', 'regex:/^[A-Z]{3}$/']]);
        }

        return $this->write($request, $client, 'fact:create', $data, fn (): array => ['fact' => $this->memory->version(strtolower($client), $this->actor($request), 'fact', $data)]);
    }

    public function kit(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['colors', 'typography', 'tone', 'restrictions', 'disclaimers', 'languages', 'logo_asset_ids', 'parent_id']);
        $data = $request->validate(['colors' => ['required', 'array', 'min:1', 'max:20'], 'colors.*' => ['string', 'regex:/^#[a-fA-F0-9]{6}$/'],
            'typography' => ['required', 'array', 'min:1', 'max:20'], 'typography.*' => ['string', 'max:200'], 'tone' => ['required', 'string', 'max:4000'],
            'restrictions' => ['present', 'array', 'max:30'], 'restrictions.*' => ['string', 'max:500'], 'disclaimers' => ['present', 'array', 'max:30'], 'disclaimers.*' => ['string', 'max:500'],
            'languages' => ['required', 'array', 'min:1', 'max:3'], 'languages.*' => ['distinct', Rule::in(['en', 'ckb', 'ar'])],
            'logo_asset_ids' => ['present', 'array', 'max:10'], 'logo_asset_ids.*' => ['distinct', 'uuid'], 'parent_id' => ['nullable', 'uuid']]);

        foreach (['colors', 'typography'] as $field) {
            if (array_is_list($data[$field])) {
                throw ValidationException::withMessages([$field => 'Provide a named object, not a list.']);
            }
            foreach (array_keys($data[$field]) as $name) {
                if (! is_string($name) || preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $name) !== 1) {
                    throw ValidationException::withMessages([$field => 'Use short named keys.']);
                }
            }
        }

        return $this->write($request, $client, 'brand_kit:create', $data, fn (): array => ['brand_kit' => $this->memory->version(strtolower($client), $this->actor($request), 'brand_kit', $data)]);
    }

    public function asset(Request $request, string $client): JsonResponse
    {
        $this->authorize($client, true);
        $this->known($request, ['image', 'provenance_note', 'license_type', 'license_holder', 'license_basis', 'license_expires_at']);
        $data = $request->validate([
            'image' => ['required', 'file', 'max:8192'], 'provenance_note' => ['required', 'string', 'max:2000'],
            // Licence fields (p3.qa) are optional here; an asset without them fails the graphic QA licence check.
            'license_type' => ['nullable', 'in:owned,licensed,stock,client_supplied,ai_generated'], 'license_holder' => ['nullable', 'string', 'max:200'],
            'license_basis' => ['nullable', 'string', 'max:500'], 'license_expires_at' => ['nullable', 'date'],
        ]);
        $upload = $request->file('image');
        if (! $upload instanceof UploadedFile) {
            throw ValidationException::withMessages(['image' => 'Upload an image.']);
        }
        $image = RasterUpload::fromUpload($upload);

        return $this->write($request, $client, 'asset:create', ['original_sha256' => $image->originalSha256, 'provenance_note' => $data['provenance_note'], 'license' => [$data['license_type'] ?? null, $data['license_holder'] ?? null, $data['license_basis'] ?? null, $data['license_expires_at'] ?? null]], function () use ($client, $request, $image, $data): array {
            $id = (string) Str::uuid7();
            $key = 'client_assets/'.strtolower($client).'/'.$id.'.png';
            if (! Storage::disk('local')->put($key, $image->png)) {
                throw new RuntimeException('Asset storage is unavailable.');
            }
            $path = Storage::disk('local')->path($key);
            chmod($path, 0600);
            $asset = ClientAsset::query()->create(['id' => $id, 'client_id' => strtolower($client), 'storage_key' => $key,
                'sha256' => $image->sha256, 'original_sha256' => $image->originalSha256, 'mime' => 'image/png', 'width' => $image->width, 'height' => $image->height,
                'byte_length' => strlen($image->png), 'provenance_note' => $data['provenance_note'], 'created_by' => $this->actor($request), 'created_at' => now(),
                'license_type' => $data['license_type'] ?? null, 'license_holder' => $data['license_holder'] ?? null, 'license_basis' => $data['license_basis'] ?? null, 'license_expires_at' => $data['license_expires_at'] ?? null]);

            return ['asset' => $this->memory->asset($asset->refresh())];
        });
    }

    public function approveFact(Request $request, string $client, string $fact): JsonResponse
    {
        return $this->approve($request, $client, $fact, 'fact');
    }

    public function approveKit(Request $request, string $client, string $kit): JsonResponse
    {
        return $this->approve($request, $client, $kit, 'brand_kit');
    }

    public function approveAsset(Request $request, string $client, string $asset): JsonResponse
    {
        return $this->approve($request, $client, $asset, 'asset');
    }

    public function file(string $client, string $asset): BinaryFileResponse
    {
        $this->authorize($client);
        $row = ClientAsset::query()->where('client_id', strtolower($client))->where('kind', 'image')->findOrFail($asset);
        $key = (string) $row->getAttribute('storage_key');
        $path = Storage::disk('local')->path($key);
        if (! is_file($path) || hash_file('sha256', $path) !== $row->getAttribute('sha256')) {
            throw new RuntimeException('Asset integrity check failed.');
        }

        return response()->download($path, $row->getKey().'.png', ['Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function approve(Request $request, string $client, string $id, string $kind): JsonResponse
    {
        $this->authorize($client, true);
        Gate::authorize('control-ai');
        $this->known($request, ['expected_version']);
        $data = $request->validate(['expected_version' => [$kind === 'asset' ? 'sometimes' : 'required', 'integer', 'min:1']]);

        return $this->write($request, $client, $kind.':approve:'.strtolower($id), $data, fn (): array => [$kind => $this->memory->approve(strtolower($client), strtolower($id), $this->actor($request), $kind, isset($data['expected_version']) ? (int) $data['expected_version'] : null)]);
    }

    private function authorize(string $client, bool $write = false): void
    {
        $model = Client::query()->findOrFail($client);
        Gate::authorize('view', $model);
        if ($write) {
            Gate::authorize('manage-clients');
        }
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  \Closure(): array<string, mixed>  $work
     */
    private function write(Request $request, string $client, string $operation, array $input, \Closure $work): JsonResponse
    {
        try {
            $result = $this->writes->run(strtolower($client), $this->actor($request), $operation, (string) $request->header('Idempotency-Key'), $input, $work);
        } catch (IdempotencyConflict $e) {
            return ApiResponse::error('idempotency_conflict', $e->getMessage(), 409);
        }

        return ApiResponse::ok($result['data'], $result['created'] ? 201 : 200);
    }

    /** @param list<string> $fields */
    private function known(Request $request, array $fields): void
    {
        if (array_diff(array_keys($request->all()), $fields) !== []) {
            throw ValidationException::withMessages(['input' => 'Unsupported memory fields or local paths.']);
        }
    }
}
