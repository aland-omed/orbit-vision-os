<?php

declare(strict_types=1);

namespace App\Modules\Roles\Domain;

use RuntimeException;

/** A step records a prompt version that is not stored (deleted database, wrong label). */
final class PromptVersionMissing extends RuntimeException {}
