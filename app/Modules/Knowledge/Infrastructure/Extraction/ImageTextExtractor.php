<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure\Extraction;

use Throwable;

/** Image text through local tesseract only. Without OCR the document needs manual text; nothing is guessed. */
final class ImageTextExtractor implements TextExtractor
{
    public function extract(string $path): ExtractionResult
    {
        $binary = LocalTool::find('tesseract', is_string(config('orbit.knowledge.tesseract')) ? config('orbit.knowledge.tesseract') : null);
        if ($binary === null) {
            return ExtractionResult::needsManualText('No OCR tool (tesseract) is available on this machine. Enter the text from the image manually.');
        }
        $label = LocalTool::version($binary, '--version');
        try {
            $r = LocalTool::run([$binary, $path, 'stdout'], 90);
        } catch (Throwable) {
            return ExtractionResult::failed('OCR did not finish.', $label);
        }
        $text = trim($r['out']);
        if ($r['code'] !== 0 || ! mb_check_encoding($text, 'UTF-8')) {
            return ExtractionResult::failed('OCR failed on this image.', $label);
        }
        if ($text === '') {
            return ExtractionResult::needsManualText('OCR found no text in the image. Enter the text manually.', $label);
        }

        return ExtractionResult::text($text, $label);
    }
}
