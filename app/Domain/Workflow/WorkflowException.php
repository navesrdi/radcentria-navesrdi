<?php

namespace App\Domain\Workflow;

use RuntimeException;

/** A business-rule rejection safe to show to the user (no sensitive details). */
class WorkflowException extends RuntimeException
{
    public static function stale(): self
    {
        return new self('This case was updated by another professional. Review the latest information before continuing.', 409);
    }
}
