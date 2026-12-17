<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure\Extraction;

/** Outcome of one local extraction attempt. Text is present only when status is `extracted`. */
final readonly class ExtractionResult
{
    private function __construct(public string $status, public ?string $text, public ?string $extractor, public string $note) {}

    public static function text(string $text, string $extractor): self
    {
        return new self('extracted', $text, $extractor, 'Text extracted locally.');
    }

    public static function unavailable(string $note): self
    {
        return new self('extractor_unavailable', null, null, $note);
    }

    public static function needsManualText(string $note, ?string $extractor = null): self
    {
        return new self('needs_manual_text', null, $extractor, $note);
    }

    public static function failed(string $note, ?string $extractor = null): self
    {
        return new self('failed', null, $extractor, $note);
    }
}
