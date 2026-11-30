<?php

namespace App\Services\Employer;

use RuntimeException;

/** Login refused; getMessage() is the machine code the portal maps to a translated message. */
class EmployerAuthException extends RuntimeException
{
    public const STATUS = [
        'invalid_credentials' => 422,
        'password_not_set' => 422,
        'account_disabled' => 403,
        'account_locked' => 423,
        'not_allowed' => 403,
        'company_not_selected' => 409,
        'otp_invalid' => 422,
        'otp_expired' => 410,
    ];

    public function status(): int
    {
        return self::STATUS[$this->getMessage()] ?? 422;
    }
}
