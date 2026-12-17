<?php

declare(strict_types=1);

namespace App\Modules\Workflows\Domain;

use RuntimeException;

/** The agent panel's `step` tab: the step is not this role's, not visible, or not in the focus. */
final class StepNotInPanel extends RuntimeException {}
