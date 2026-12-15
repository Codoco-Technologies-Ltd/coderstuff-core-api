<?php

namespace App\Modules\Core\Billing;

use RuntimeException;

/** The request cannot be done in the company's billing state. The message is a short code. */
class BillingException extends RuntimeException {}
