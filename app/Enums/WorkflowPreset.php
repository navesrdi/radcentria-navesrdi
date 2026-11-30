<?php

namespace App\Enums;

/**
 * Example workflow presets (illustrative, not legal rules).
 */
enum WorkflowPreset: string
{
    case StandingProtocol = 'standing_protocol';
    case PhysicianFirst = 'physician_first';

    public function label(): string
    {
        return match ($this) {
            self::StandingProtocol => 'Standing protocol (Brazil-style)',
            self::PhysicianFirst => 'Physician-first (US-style)',
        };
    }

    public function summary(): string
    {
        return match ($this) {
            self::StandingProtocol => 'The technologist selects a pre-approved protocol; exceptions go to the radiologist.',
            self::PhysicianFirst => 'The radiologist assigns the protocol before the technologist acquires.',
        };
    }
}
