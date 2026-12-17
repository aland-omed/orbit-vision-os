<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Costs\Domain\Usd;
use Illuminate\Support\Str;

/**
 * Body of `POST /internal/v1/images/record` (docs/API-CONTRACTS.md section B), shared with
 * `services/agent/src/contracts/imageRecord.ts` through `contracts/fixtures/image_record.json`.
 */
final readonly class ImageRecordPayload
{
    private const NAME = 'image_record';

    /**
     * @param  array<string, mixed>  $moderation
     * @param  list<string>  $referenceAssetIds
     * @param  list<array{index: int, mime: string, width: int, height: int, sha256: string, data_base64: string}>  $outputs
     */
    public function __construct(
        public string $stepId,
        public string $operation,
        public string $model,
        public string $size,
        public string $quality,
        public string $background,
        public int $images,
        public int $inputTokens,
        public int $outputTokens,
        public ?int $inputTextTokens,
        public ?int $inputImageTokens,
        public Usd $usdEstimate,
        public array $moderation,
        public string $promptSha256,
        public string $promptText,
        public ?string $promptRef,
        public array $referenceAssetIds,
        public ?string $maskAssetId,
        public array $outputs,
        public string $idempotencyKey,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $str = function (string $key, ?string $pattern = null) use ($data): string {
            $v = $data[$key] ?? null;
            if (! is_string($v) || $v === '' || ($pattern !== null && preg_match($pattern, $v) !== 1)) {
                throw ContractViolation::field(self::NAME, $key, $pattern === null ? 'a non-empty string' : "a string matching {$pattern}");
            }

            return $v;
        };
        $stepId = $str('step_id');
        if (! Str::isUuid($stepId)) {
            throw ContractViolation::field(self::NAME, 'step_id', 'a UUID');
        }
        if (($data['provider'] ?? null) !== 'openai') {
            throw ContractViolation::field(self::NAME, 'provider', '"openai"');
        }
        $images = $data['images'] ?? null;
        $usage = $data['usage'] ?? null;
        $moderation = $data['moderation'] ?? null;
        $prompt = $data['prompt'] ?? null;
        $outputs = $data['outputs'] ?? null;
        if (! is_int($images) || $images < 1 || $images > 3) {
            throw ContractViolation::field(self::NAME, 'images', 'an integer from 1 to 3');
        }
        $nonNegative = fn (mixed $v): bool => is_int($v) && $v >= 0;
        if (! is_array($usage) || ! $nonNegative($usage['input_tokens'] ?? null) || ! $nonNegative($usage['output_tokens'] ?? null)
            || (array_key_exists('input_text_tokens', $usage) && ! $nonNegative($usage['input_text_tokens']))
            || (array_key_exists('input_image_tokens', $usage) && ! $nonNegative($usage['input_image_tokens']))) {
            throw ContractViolation::field(self::NAME, 'usage', 'an object with non-negative integer input_tokens and output_tokens (and optional input_text_tokens, input_image_tokens)');
        }
        $str('size', '/^\d+x\d+$/');
        $str('quality', '/^(low|medium|high|xhigh|max)$/');
        $str('background', '/^(transparent|opaque|auto)$/');
        $model = $str('model', '/^gpt-image-2\.5-(flare|sunburst)$/');
        if (! is_array($moderation) || array_is_list($moderation) && $moderation !== []) {
            throw ContractViolation::field(self::NAME, 'moderation', 'an object');
        }
        if (! is_array($prompt) || ! is_string($prompt['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $prompt['sha256']) !== 1
            || ! is_string($prompt['text'] ?? null) || $prompt['text'] === '' || mb_strlen($prompt['text']) > 4000
            || (($prompt['ref'] ?? null) !== null && (! is_string($prompt['ref']) || $prompt['ref'] === '' || mb_strlen($prompt['ref']) > 200))) {
            throw ContractViolation::field(self::NAME, 'prompt', 'an object with sha256, text (1-4000 characters) and optional ref');
        }
        $refs = $data['reference_asset_ids'] ?? null;
        if (! is_array($refs) || ! array_is_list($refs) || count($refs) > 16 || array_filter($refs, fn (mixed $r): bool => ! is_string($r) || ! Str::isUuid($r)) !== []) {
            throw ContractViolation::field(self::NAME, 'reference_asset_ids', 'a list of at most 16 UUIDs');
        }
        $mask = $data['mask_asset_id'] ?? null;
        if ($mask !== null && (! is_string($mask) || ! Str::isUuid($mask))) {
            throw ContractViolation::field(self::NAME, 'mask_asset_id', 'a UUID or null');
        }
        if (! is_array($outputs) || ! array_is_list($outputs) || count($outputs) !== $images) {
            throw ContractViolation::field(self::NAME, 'outputs', 'a list with exactly `images` entries');
        }
        $checked = [];
        foreach ($outputs as $i => $o) {
            if (! is_array($o) || ($o['index'] ?? null) !== $i || ($o['mime'] ?? null) !== 'image/png'
                || ! is_int($o['width'] ?? null) || ! is_int($o['height'] ?? null) || $o['width'] < 1 || $o['height'] < 1
                || ! is_string($o['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $o['sha256']) !== 1
                || ! is_string($o['data_base64'] ?? null) || $o['data_base64'] === '' || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $o['data_base64']) !== 1) {
                throw ContractViolation::field(self::NAME, "outputs.{$i}", '{index, mime: image/png, width, height, sha256, data_base64}');
            }
            $checked[] = ['index' => $i, 'mime' => 'image/png', 'width' => $o['width'], 'height' => $o['height'], 'sha256' => $o['sha256'], 'data_base64' => $o['data_base64']];
        }
        try {
            $usd = Usd::of($str('usd_estimate', '/^\d{1,6}(\.\d{1,6})?$/'));
        } catch (\InvalidArgumentException) {
            throw ContractViolation::field(self::NAME, 'usd_estimate', 'a decimal string');
        }

        return new self(
            stepId: strtolower($stepId),
            operation: $str('operation', '/^image\.(generate|edit)$/'),
            model: $model,
            size: $str('size'),
            quality: $str('quality'),
            background: $str('background'),
            images: $images,
            inputTokens: $usage['input_tokens'],
            outputTokens: $usage['output_tokens'],
            inputTextTokens: $usage['input_text_tokens'] ?? null,
            inputImageTokens: $usage['input_image_tokens'] ?? null,
            usdEstimate: $usd,
            moderation: $moderation,
            promptSha256: $prompt['sha256'],
            promptText: $prompt['text'],
            promptRef: $prompt['ref'] ?? null,
            referenceAssetIds: array_map(strtolower(...), $refs),
            maskAssetId: $mask === null ? null : strtolower($mask),
            outputs: $checked,
            idempotencyKey: $str('idempotency_key', '/^[A-Za-z0-9:._-]{8,255}$/'),
        );
    }
}
