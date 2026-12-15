<?php

namespace App\Modules\Core\Billing\Payments;

use RuntimeException;

/** The gateway could not be reached or gave no usable answer. Nothing is decided; the callback is tried again. */
class GatewayUnavailable extends RuntimeException {}
