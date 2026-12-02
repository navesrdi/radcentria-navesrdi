<?php

namespace App\Domain\Cases;

use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;

/**
 * Clinical Readiness (projection only): one row per readiness dimension, derived from the existing engine and guard.
 * It never decides or authorizes anything (the guard still does), and it shows no probabilities: each row is
 * ok / pending / blocked / not applicable, with the reason and who acts next.
 */
class ClinicalReadiness
{
    public function __construct(private readonly ClinicalGuard $guard, private readonly CasePresenter $presenter) {}

    public function for(ImagingCase $case): array
    {
        $s = $case->state;
        $policy = WorkflowPolicy::for($case);
        $result = app(ScreeningEngine::class)->evaluate($case);
        $unresolved = $this->guard->unresolvedFindings($case, $result);
        $mri = array_filter($unresolved, fn ($f) => str_starts_with($f['ruleId'], 'mri.'));
        $other = array_filter($unresolved, fn ($f) => ! str_starts_with($f['ruleId'], 'mri.') && ! str_starts_with($f['ruleId'], 'gbca.'));
        $past = fn (CaseState ...$st) => ! in_array($s, [CaseState::Draft, ...$st], true);
        $order = ImagingOrder::where('imaging_case_id', $case->id)->latest('id')->first();
        $protocolReason = $this->guard->protocolBlocker($case);
        $consent = $this->guard->consentBlocker($case);
        $row = fn (string $key, string $label, string $status, ?string $detail = null, ?string $owner = null) => compact('key', 'label', 'status', 'detail', 'owner');

        return [
            $row('order', __('Valid order'), 'ok', $order ? __('Linked order :ref', ['ref' => $order->reference]) : __('Exam order recorded on the case (synthetic)')),
            $row('identity', __('Patient identity'), 'ok', $case->patient->name),
            $row('indication', __('Clinical indication'), $case->clinical_indication ? 'ok' : 'pending', $case->clinical_indication ? __($case->clinical_indication) : __('Not stated: clarify with the requesting physician')),
            $row('prescreening', __('Pre-screening'), $s === CaseState::Draft ? 'pending' : 'ok', null, $s === CaseState::Draft ? __('Patient') : null),
            $row('nursing', __('Nursing review'), ! $policy->nursingRequired() ? 'not_applicable' : ($past(CaseState::IntakeSubmitted, CaseState::NursingReview) ? 'ok' : 'pending'), null, __('Nurse')),
            $row('protocol', __('Protocol compatibility'), $protocolReason ? ($case->protocol_id ? 'blocked' : 'pending') : 'ok', $protocolReason, Role::from($policy->protocolActor()->value)->label()),
            $row('contrast', __('Contrast safety'), $case->modality === 'MR' && $case->contrast === 'none' ? 'not_applicable' : ($other ? 'blocked' : 'ok'),
                $other ? implode(' · ', array_map(fn ($f) => self::plain($f), $other)) : null, $other ? __('Radiologist') : null),
            $row('mri', __('MRI safety'), $case->modality !== 'MR' ? 'not_applicable' : ($mri ? 'blocked' : 'ok'),
                $mri ? implode(' · ', array_map(fn ($f) => self::plain($f), $mri)) : null, $mri ? __('MR safety team') : null),
            $row('consent', __('Consent'), ($policy->settings['consent_required'] ?? false) ? ($consent ? 'blocked' : 'ok') : 'not_applicable', $consent),
            $row('review', __('Radiologist review'), $unresolved ? 'blocked' : ($this->guard->resolvingDecision($case) ? 'ok' : 'not_applicable'),
                $unresolved ? __(':n open finding(s) need an explicit decision or verification', ['n' => count($unresolved)]) : null, $unresolved ? __('Radiologist') : null),
            $row('next', __('Next action'), $s->isTerminal() ? 'ok' : 'pending', $s->label(), $this->presenter->ownerFor($case)),
        ];
    }

    /** A finding in words for the screen (rule ids stay in the technical audit and the decision binding). */
    private static function plain(array $f): string
    {
        $m = trim((string) ($f['message'] ?? ''));

        return $m !== '' ? (mb_strlen($m) > 140 ? mb_substr($m, 0, 137).'…' : $m) : str_replace(['.', '_'], [': ', ' '], (string) ($f['key'] ?? $f['ruleId']));
    }
}
