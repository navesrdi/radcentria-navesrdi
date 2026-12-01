<?php

namespace App\Domain\Passport;

use RuntimeException;

class PassportException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('This passport is not valid for your account. It may have expired, been used or revoked. Ask the patient to show a new one, or search the worklist.'));
    }
}
