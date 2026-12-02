<?php

namespace App\Enums;

/**
 * Legacy column values kept for data compatibility. Since the 2026-12-02 unification there is ONE clinical model —
 * patient-centered, radiologist-led, AI-assisted — and both values behave identically (see WorkflowPolicy).
 */
enum WorkflowPreset: string
{
    case StandingProtocol = 'standing_protocol';
    case PhysicianFirst = 'physician_first';

    public function label(): string
    {
        return __('RadCentria workflow');
    }

    public function exampleLabel(): string
    {
        return __('Patient-centered. Radiologist-led. AI-assisted.');
    }

    public function summary(): string
    {
        return __('Marie recommends, the radiologist authorizes the protocol, the technologist verifies safety and acquires.');
    }
}
