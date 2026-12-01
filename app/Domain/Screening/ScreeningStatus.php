<?php

namespace App\Domain\Screening;

enum ScreeningStatus: string
{
    case Complete = 'SCREENING_COMPLETE';
    case InformationRequired = 'INFORMATION_REQUIRED';
    case ClinicianReviewRequired = 'CLINICIAN_REVIEW_REQUIRED';
    case OutOfScope = 'OUT_OF_SCOPE';
    case UrgentHandoff = 'URGENT_HANDOFF';

    public function label(): string
    {
        return __(match ($this) {
            self::Complete => 'Screening complete — no flags among evaluated rules (not a permission to inject)',
            self::InformationRequired => 'Information required',
            self::ClinicianReviewRequired => 'Clinician review required',
            self::OutOfScope => 'Out of scope for this rule set',
            self::UrgentHandoff => 'Urgent handoff',
        });
    }

    public function severity(): int
    {
        return match ($this) {
            self::Complete => 0,
            self::InformationRequired => 1,
            self::ClinicianReviewRequired => 2,
            self::OutOfScope => 3,
            self::UrgentHandoff => 4,
        };
    }
}
