<?php

namespace App\Modules\Core\Events;

use RuntimeException;

/** The events stay in the outbox and are sent on a later run. */
class BrokerUnavailable extends RuntimeException {}
