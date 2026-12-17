<?php

declare(strict_types=1);

namespace App\Modules\Knowledge\Infrastructure\Extraction;

interface TextExtractor
{
    public function extract(string $path): ExtractionResult;
}
