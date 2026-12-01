<?php

namespace App\Enums;

enum Role: string
{
    case Patient = 'patient';
    case Nurse = 'nurse';
    case Technologist = 'technologist';
    case Radiologist = 'radiologist';
    case Admin = 'admin';

    public function label(): string
    {
        return __(match ($this) {
            self::Patient => 'Patient',
            self::Nurse => 'Nurse',
            self::Technologist => 'Technologist',
            self::Radiologist => 'Radiologist',
            self::Admin => 'Admin',
        });
    }

    public function isStaff(): bool
    {
        return $this !== self::Patient;
    }
}
