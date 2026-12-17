<?php

declare(strict_types=1);

namespace App\Modules\Costs\Domain;

use InvalidArgumentException;

/**
 * Pinned Images API rates and Laravel's own pre-call estimate (docs/API-CONTRACTS.md, "Image tools").
 *
 * Rates are USD per million tokens, so tokens times the rate is exactly micro-dollars: all
 * arithmetic here is integer. Both gpt-image-2.5 models share the rates (pricing page, fetched
 * 2026-11-03). The estimate is an upper bound: output tokens per image come from a table scaled by
 * pixels, not from provider measurements. Mirrored by services/agent/src/images/cost.ts and checked
 * against contracts/fixtures/image_estimates.json on both sides.
 */
final class ImagePricing
{
    public const MODELS = ['gpt-image-2.5-flare', 'gpt-image-2.5-sunburst'];

    public const QUALITIES = ['low', 'medium', 'high', 'xhigh', 'max'];

    private const TEXT_INPUT = 5;

    private const IMAGE_INPUT = 8;

    private const IMAGE_OUTPUT = 30;

    /** Output tokens of one 1024x1024 image (low/medium/high are the gpt-image-1 figures; xhigh and max are 1.5x and 2x high, unmeasured). */
    private const OUTPUT_TOKENS_1MP = ['low' => 272, 'medium' => 1056, 'high' => 4160, 'xhigh' => 6240, 'max' => 8320];

    /** Upper bound of input tokens one reference image adds to an edit. */
    private const TOKENS_PER_REFERENCE = 8000;

    public static function assertModel(string $model): void
    {
        if (! in_array($model, self::MODELS, true)) {
            throw new InvalidArgumentException("Unknown image model {$model}.");
        }
    }

    /** @return array{0: int, 1: int} width, height of a valid size; throws otherwise */
    public static function parseSize(string $size): array
    {
        if (preg_match('/^([1-9]\d{0,4})x([1-9]\d{0,4})$/', $size, $m) !== 1) {
            throw new InvalidArgumentException('size must be WIDTHxHEIGHT.');
        }
        $w = (int) $m[1];
        $h = (int) $m[2];
        if (in_array($size, ['1024x1024', '1536x1024', '1024x1536'], true)) {
            return [$w, $h];
        }
        $pixels = $w * $h;
        if ($w % 16 !== 0 || $h % 16 !== 0 || max($w, $h) > 3840 || $pixels < 655_360 || $pixels > 8_294_400 || max($w, $h) > 3 * min($w, $h)) {
            throw new InvalidArgumentException('Custom sizes need both sides multiples of 16, no side over 3840, an aspect ratio within 3:1 and 655,360 to 8,294,400 pixels.');
        }

        return [$w, $h];
    }

    public static function outputTokensPerImage(string $quality, string $size): int
    {
        if (! isset(self::OUTPUT_TOKENS_1MP[$quality])) {
            throw new InvalidArgumentException("Unknown quality {$quality}.");
        }
        [$w, $h] = self::parseSize($size);

        // Round half up, in integers: base * pixels / 1024^2.
        return intdiv(self::OUTPUT_TOKENS_1MP[$quality] * $w * $h + 524_288, 1_048_576);
    }

    /** Upper-bound cost of a call before it is made. */
    public static function estimate(string $model, string $operation, string $size, string $quality, int $n, int $promptChars, int $referenceImages): Usd
    {
        self::assertModel($model);
        if ($n < 1 || $n > 3 || ! in_array($operation, ['image.generate', 'image.edit'], true)) {
            throw new InvalidArgumentException('n must be 1 to 3 and the operation image.generate or image.edit.');
        }
        $text = intdiv(max(1, $promptChars) + 2, 3);
        $image = $operation === 'image.edit' ? $referenceImages * self::TOKENS_PER_REFERENCE : 0;
        $out = $n * self::outputTokensPerImage($quality, $size);

        return self::fromMicros($text * self::TEXT_INPUT + $image * self::IMAGE_INPUT + $out * self::IMAGE_OUTPUT);
    }

    public static function estimateOutputTokens(string $quality, string $size, int $n): int
    {
        return $n * self::outputTokensPerImage($quality, $size);
    }

    /**
     * Cost of a finished call from its usage. Without the text/image split of the input, every input
     * token is priced at the (higher) image rate.
     */
    public static function cost(int $inputTokens, int $outputTokens, ?int $inputTextTokens, ?int $inputImageTokens): Usd
    {
        if ($inputTextTokens !== null && $inputImageTokens !== null && $inputTextTokens + $inputImageTokens === $inputTokens) {
            $in = $inputTextTokens * self::TEXT_INPUT + $inputImageTokens * self::IMAGE_INPUT;
        } else {
            $in = $inputTokens * self::IMAGE_INPUT;
        }

        return self::fromMicros($in + $outputTokens * self::IMAGE_OUTPUT);
    }

    private static function fromMicros(int $micros): Usd
    {
        return Usd::of(sprintf('%d.%06d', intdiv($micros, 1_000_000), $micros % 1_000_000));
    }
}
