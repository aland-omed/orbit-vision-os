<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure\Extraction;

use Throwable;

/** PDF text through local pdftotext. A missing tool is `extractor_unavailable`, never invented text. */
final class PdfTextExtractor implements TextExtractor
{
    public const MAX_TEXT_BYTES = 400_000;

    public function extract(string $path): ExtractionResult
    {
        $binary = LocalTool::find('pdftotext', is_string(config('orbit.knowledge.pdftotext')) ? config('orbit.knowledge.pdftotext') : null);
        if ($binary === null) {
            return ExtractionResult::unavailable('pdftotext (poppler) is not installed on this machine. Install it and retry, or enter the text manually.');
        }
        $label = LocalTool::version($binary, '-v');
        try {
            $r = LocalTool::run([$binary, '-layout', '-enc', 'UTF-8', '-nopgbrk', $path, '-']);
        } catch (Throwable) {
            return ExtractionResult::failed('pdftotext did not finish.', $label);
        }
        if ($r['code'] !== 0) {
            return ExtractionResult::failed('pdftotext could not read this PDF.', $label);
        }
        $text = trim($r['out']);
        if (! mb_check_encoding($text, 'UTF-8')) {
            return ExtractionResult::failed('pdftotext returned text that is not valid UTF-8.', $label);
        }
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            $text = mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8');
        }
        if ($text === '') {
            return ExtractionResult::needsManualText('The PDF has no text layer (probably scanned). Enter the text manually.', $label);
        }

        return ExtractionResult::text($text, $label);
    }
}
