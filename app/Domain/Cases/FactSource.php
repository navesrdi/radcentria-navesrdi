<?php

namespace App\Domain\Cases;

enum FactSource: string
{
    case PatientReported = 'patient_reported';
    case StaffConfirmed = 'staff_confirmed';
    case Imported = 'imported';
    case Calculated = 'calculated';

    public function label(): string
    {
        return match ($this) {
            self::PatientReported => 'Patient-reported',
            self::StaffConfirmed => 'Staff-confirmed',
            self::Imported => 'Imported',
            self::Calculated => 'Calculated',
        };
    }
}
