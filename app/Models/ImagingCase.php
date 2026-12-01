<?php

namespace App\Models;

use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\WorkflowPreset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The single shared, versioned imaging case. State changes only through WorkflowEngine.
 */
class ImagingCase extends Model
{
    // Server-side code only; controllers never mass-assign request input into this model.
    protected $guarded = ['id', 'state', 'version'];

    /** Pin the effective workflow policy when a case is created (WorkflowPolicy::for reads it). */
    protected static function booted(): void
    {
        static::creating(function (ImagingCase $case) {
            if ($case->policy_snapshot === null && $case->institution_id) {
                $institution = Institution::find($case->institution_id);
                if ($institution) {
                    $case->policy_snapshot = WorkflowPolicy::forInstitution($institution, $case->sandbox_key)->snapshot();
                    $case->policy_version = 1;
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'state' => CaseState::class,
            'preset' => WorkflowPreset::class,
            'scheduled_at' => 'datetime',
            'intake_submitted_at' => 'datetime',
            'is_sandbox' => 'boolean',
            'version' => 'integer',
            'policy_snapshot' => 'array',
            'policy_version' => 'integer',
            'quarantined_at' => 'datetime',
        ];
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function protocol(): BelongsTo
    {
        return $this->belongsTo(Protocol::class);
    }

    public function facts(): HasMany
    {
        return $this->hasMany(CaseFact::class);
    }

    public function screeningResults(): HasMany
    {
        return $this->hasMany(ScreeningResult::class);
    }

    public function latestScreening(): HasOne
    {
        return $this->hasOne(ScreeningResult::class)->latestOfMany();
    }

    public function escalations(): HasMany
    {
        return $this->hasMany(Escalation::class);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(ClinicianDecision::class);
    }

    public function latestDecision(): HasOne
    {
        return $this->hasOne(ClinicianDecision::class)->latestOfMany();
    }

    public function qrTokens(): HasMany
    {
        return $this->hasMany(QrToken::class);
    }

    public function auditEvents(): HasMany
    {
        return $this->hasMany(AuditEvent::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CaseMessage::class);
    }

    public function agentRuns(): HasMany
    {
        return $this->hasMany(AgentRun::class);
    }

    public function assignedNurse(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_nurse_id');
    }

    public function assignedTechnologist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_technologist_id');
    }

    public function assignedRadiologist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_radiologist_id');
    }

    public function urgentAlerts(): HasMany
    {
        return $this->hasMany(UrgentAlert::class);
    }

    public function openEscalation(): ?Escalation
    {
        return $this->escalations()->where('status', 'OPEN')->latest('id')->first();
    }

    public function scopeForInstitution(Builder $q, int $institutionId): Builder
    {
        return $q->where('institution_id', $institutionId);
    }
}
