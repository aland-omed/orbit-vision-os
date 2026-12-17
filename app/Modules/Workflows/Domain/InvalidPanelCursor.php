<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use InvalidArgumentException;

/** The agent panel's `before` cursor is not one of the role's visible terminal steps. */
final class InvalidPanelCursor extends InvalidArgumentException {}
