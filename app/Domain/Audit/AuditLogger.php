<?php

namespace App\Domain\Audit;

use App\Models\AuditEvent;
use App\Models\ImagingCase;
use App\Models\User;

/**
 * Records who did what and which field names changed — never medical payload or secrets.
 */
class AuditLogger
{
    /**
     * @param  list<string>  $changedFields  field names only
     */
    public static function record(
        string $eventType,
        ?User $actor,
        ?ImagingCase $case = null,
        array $changedFields = [],
        ?string $fromState = null,
        ?string $toState = null,
        ?int $institutionId = null,
    ): AuditEvent {
        return AuditEvent::create([
            'institution_id' => $institutionId ?? $case?->institution_id ?? $actor?->institution_id,
            'imaging_case_id' => $case?->id,
            'actor_id' => $actor?->id,
            'actor_role' => $actor?->role?->value ?? ($actor ? null : 'system'),
            'event_type' => $eventType,
            'changed_fields' => array_values($changedFields),
            'from_state' => $fromState,
            'to_state' => $toState,
            'case_version' => $case?->version,
            // Scope: an admin only sees events of their own sandbox (or of the shared seed when NULL).
            'sandbox_key' => $case?->sandbox_key ?? $actor?->sandbox_key,
        ]);
    }
}
