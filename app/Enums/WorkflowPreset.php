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
        return __(match ($this) {
            self::StandingProtocol => 'Standing protocol (Brazil-style)',
            self::PhysicianFirst => 'Physician-first (US-style)',
        });
    }

    /** Illustrative example only — not a claim about every institution in that country. */
    public function exampleLabel(): string
    {
        return __(match ($this) {
            self::StandingProtocol => 'Brazil-style example',
            self::PhysicianFirst => 'US-style example',
        });
    }

    public function summary(): string
    {
        return __(match ($this) {
            self::StandingProtocol => 'The technologist selects a pre-approved protocol; exceptions go to the radiologist.',
            self::PhysicianFirst => 'The radiologist assigns the protocol before the technologist acquires.',
        });
    }
}
