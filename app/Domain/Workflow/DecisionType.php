<?php

namespace App\Domain\Workflow;

enum DecisionType: string
{
    case Approve = 'approve';
    case ModifyProtocol = 'modify_protocol';
    case RequestInformation = 'request_information';
    case Decline = 'decline';
    case AssignProtocol = 'assign_protocol';

    public function label(): string
    {
        return match ($this) {
            self::Approve => 'Approve (simulated)',
            self::ModifyProtocol => 'Modify protocol (simulated)',
            self::RequestInformation => 'Request information',
            self::Decline => 'Decline (simulated)',
            self::AssignProtocol => 'Protocol assigned by radiologist (simulated)',
        };
    }

    /** Decisions that let acquisition proceed. */
    public function permitsAcquisition(): bool
    {
        return in_array($this, [self::Approve, self::ModifyProtocol, self::AssignProtocol], true);
    }
}
