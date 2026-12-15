<?php

namespace App\Modules\Core\Billing;

use RuntimeException;

/** Thrown inside a transaction to undo it when the plan has no room left. */
class LimitReached extends RuntimeException {}
