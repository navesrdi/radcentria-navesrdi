<?php

namespace App\Domain\Workflow;

use App\Domain\Audit\AuditLogger;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Explicit application of a changed institution/sandbox policy to ACTIVE cases (Sprint 5, P0 1.4).
 *
 * Each case carries a pinned policy snapshot and version. When an admin changes toggles, every active case whose
 * effective policy differs gets: a new pinned snapshot, policy_version + 1, an audit record (from → to version),
 * and revalidation. Cases past protocol review whose assignment was made under different rules (protocol actor
 * changed) or that now have unresolved blockers go to HOLD, and their latest decision is marked stale.
 * History is preserved (audit + stale decisions are never deleted).
 */
class PolicyVersioning
{
    /** States in which an assignment / decision made under the old policy may no longer be valid. */
    private const REVALIDATE = [CaseState::ProtocolAssigned, CaseState::DecisionRecorded, CaseState::ReadyForAcquisition];

    public function __construct(private readonly ClinicalGuard $guard) {}

    /** @return array{applied:int, held:int} */
    public function applyToActiveCases(Institution $institution, ?string $sandboxKey, ?User $actor): array
    {
        $terminal = array_map(fn ($s) => $s->value, array_filter(CaseState::cases(), fn ($s) => $s->isTerminal()));
        $q = ImagingCase::where('institution_id', $institution->id)->whereNotIn('state', $terminal)->whereNull('quarantined_at');
        // A sandbox change touches only that sandbox; an institution change reaches every case that inherits it.
        if ($sandboxKey !== null) {
            $q->where('sandbox_key', $sandboxKey);
        }
        $applied = 0;
        $held = 0;
        foreach ($q->get() as $case) {
            $r = $this->applyToCase($case, $actor);
            $applied += $r['applied'] ? 1 : 0;
            $held += $r['held'] ? 1 : 0;
        }

        return ['applied' => $applied, 'held' => $held];
    }

    /** @return array{applied:bool, held:bool} */
    public function applyToCase(ImagingCase $case, ?User $actor): array
    {
        return DB::transaction(function () use ($case, $actor) {
            $case->refresh();
            $old = WorkflowPolicy::for($case);
            $new = WorkflowPolicy::forInstitution($case->institution, $case->sandbox_key);
            $pinned = is_array($case->policy_snapshot) ? ($case->policy_snapshot['fingerprint'] ?? null) : null;
            if ($pinned === $new->fingerprint()) {
                return ['applied' => false, 'held' => false];
            }
            $fromVersion = (int) $case->policy_version;
            $affected = ImagingCase::where('id', $case->id)->where('version', $case->version)->update([
                'policy_snapshot' => json_encode($new->snapshot()),
                'policy_version' => $fromVersion + 1,
                'version' => $case->version + 1,
                'updated_at' => now(),
            ]);
            if ($affected !== 1) {
                throw WorkflowException::stale();
            }
            $case->refresh();
            $changed = array_keys(array_filter($new->settings, fn ($v, $k) => ($old->settings[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
            AuditLogger::record('policy.applied', $actor, $case, $changed, 'policy v'.$fromVersion, 'policy v'.($fromVersion + 1));

            $held = false;
            if (in_array($case->state, self::REVALIDATE, true)) {
                $actorChanged = $old->protocolActor() !== $new->protocolActor();
                if ($actorChanged || $this->guard->progressionBlockers($case) !== []) {
                    $decision = $case->decisions()->where('is_stale', false)->latest('id')->first();
                    $decision?->update(['is_stale' => true, 'stale_reason' => 'Institution policy changed (v'.$fromVersion.' → v'.($fromVersion + 1).')', 'stale_at' => now()]);
                    $from = $case->state;
                    ImagingCase::where('id', $case->id)->where('version', $case->version)
                        ->update(['state' => CaseState::Hold->value, 'version' => $case->version + 1, 'updated_at' => now()]);
                    $case->refresh();
                    AuditLogger::record('workflow.hold', $actor, $case, ['state', 'policy_version'], $from->value, CaseState::Hold->value);
                    $held = true;
                }
            }

            return ['applied' => true, 'held' => $held];
        });
    }
}
