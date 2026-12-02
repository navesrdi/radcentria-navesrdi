<?php

return [
    // Product name is configurable and is not proof of trademark clearance.
    'product_name' => env('APP_NAME', 'RadCentria'),

    'tagline' => 'One patient. One journey. One connected care team.',

    // One-click role entry for synthetic demo users. Never enable with real data.
    'demo_mode' => (bool) env('DEMO_MODE', false),

    // The single fictitious demo institution offered to visitors (slug). Other seeded institutions exist only for
    // multi-institution isolation and are never offered on the landing page.
    'demo_institution' => env('DEMO_INSTITUTION', 'demo-us'),

    'banner' => 'RSNA Hackathon prototype • Synthetic data only • Not for clinical use.',

    'repository_url' => env('REPOSITORY_URL', 'https://github.com/navesrdi/radcentria-navesrdi'),

    'ai' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
        'model_fast' => env('ANTHROPIC_MODEL_FAST', 'claude-haiku-5-5'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 20),
        // Lower effort keeps each step well under the host's PHP time limit.
        'effort' => env('ANTHROPIC_EFFORT', 'low'),
        'daily_call_cap' => (int) env('AI_DAILY_CALL_CAP', 500),
        // Per user per day (keyed by identity, not session, so a new session does not renew the quota).
        'session_call_cap' => (int) env('AI_SESSION_CALL_CAP', 60),
        'sandbox_daily_call_cap' => (int) env('AI_SANDBOX_DAILY_CALL_CAP', 80),
    ],

    // AfterSign Lite (report follow-up loop). Feature flag: set AFTERSIGN_ENABLED=false to hide it entirely.
    'aftersign' => [
        'enabled' => (bool) env('AFTERSIGN_ENABLED', true),
    ],

    'siim' => [
        'api_key' => env('SIIM_API_KEY'),
        'fhir_base_url' => env('SIIM_FHIR_BASE_URL', 'https://hackathon.siim.org/fhir/'),
    ],
];
