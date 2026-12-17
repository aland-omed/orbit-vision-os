<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use InvalidArgumentException;
use Opis\JsonSchema\Exceptions\SchemaException;

/** A step output schema that uses something definitions may not (references, non-schema values). */
final class UnsupportedSchema extends InvalidArgumentException implements SchemaException {}
