<?php

namespace App\Domain\Workflow;

enum CaseState: string
{
    case Draft = 'DRAFT';
    case IntakeSubmitted = 'INTAKE_SUBMITTED';
    case NursingReview = 'NURSING_REVIEW';
    case ProtocolReview = 'PROTOCOL_REVIEW';
    case ProtocolAssigned = 'PROTOCOL_ASSIGNED';
    case Escalated = 'ESCALATED';
    case DecisionRecorded = 'DECISION_RECORDED';
    case ReadyForAcquisition = 'READY_FOR_ACQUISITION';
    case AcquisitionComplete = 'ACQUISITION_COMPLETE';
    case Complete = 'COMPLETE';
    case InformationRequired = 'INFORMATION_REQUIRED';
    case Hold = 'HOLD';
    case Canceled = 'CANCELED';

    public function label(): string
    {
        return __(match ($this) {
            self::Draft => 'Pre-screening not submitted',
            self::IntakeSubmitted => 'Pre-screening submitted',
            self::NursingReview => 'Nursing review',
            self::ProtocolReview => 'Protocol review',
            self::ProtocolAssigned => 'Protocol assigned',
            self::Escalated => 'Escalated to radiologist',
            self::DecisionRecorded => 'Radiologist decision recorded',
            self::ReadyForAcquisition => 'Ready for acquisition',
            self::AcquisitionComplete => 'Acquisition complete (simulated)',
            self::Complete => 'Complete',
            self::InformationRequired => 'Information required',
            self::Hold => 'On hold — re-review needed',
            self::Canceled => 'Canceled',
        });
    }

    /** Visual tone: info | pending | review | done | neutral. Color is never the only indicator. */
    public function tone(): string
    {
        return match ($this) {
            self::Escalated, self::Hold, self::InformationRequired => 'review',
            self::Draft, self::IntakeSubmitted, self::NursingReview, self::ProtocolReview => 'pending',
            self::ProtocolAssigned, self::DecisionRecorded, self::ReadyForAcquisition => 'info',
            self::AcquisitionComplete, self::Complete => 'done',
            self::Canceled => 'neutral',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Complete, self::Canceled], true);
    }
}
