<?php

namespace App\Modules\Core\Approvals;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A request is over: approved, rejected, returned to be changed and sent again, or cancelled. The module that asked
 * listens for this and acts on its own record.
 */
final class ApprovalDecided implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly string $requestId,
        public readonly string $type,
        public readonly ?string $subjectType,
        public readonly ?string $subjectId,
        public readonly string $status,
    ) {}
}
