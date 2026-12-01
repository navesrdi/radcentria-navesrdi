<?php

namespace App\Policies;

use App\Domain\Cases\CaseAccess;
use App\Models\ImagingCase;
use App\Models\User;

class ImagingCasePolicy
{
    public function view(User $user, ImagingCase $case): bool
    {
        return CaseAccess::canView($user, $case);
    }

    /** Staff may record facts with provenance (nurse primarily; technologist/radiologist for notes and labs). */
    public function recordStaffFacts(User $user, ImagingCase $case): bool
    {
        // Closed cases are read-only.
        return $user->role->isStaff() && ! $case->state->isTerminal() && CaseAccess::canView($user, $case);
    }

    public function answerIntake(User $user, ImagingCase $case): bool
    {
        return $user->role->value === 'patient' && CaseAccess::canView($user, $case);
    }
}
