<?php

namespace App\Domain\Workflow;

use RuntimeException;

/** A business-rule rejection safe to show to the user (no sensitive details). */
class WorkflowException extends RuntimeException
{
    public static function stale(): self
    {
        return new self('This case changed since you opened it. The latest version has been loaded — please review and try again.', 409);
    }
}
