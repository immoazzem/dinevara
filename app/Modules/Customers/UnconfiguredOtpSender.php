<?php

namespace App\Modules\Customers;

use RuntimeException;

/**
 * Production fail-closed OTP sender: until a real SMS gateway is
 * configured, OTP login must fail loudly instead of silently
 * falling back to the development log sender.
 */
class UnconfiguredOtpSender implements OtpSender
{
    public function send(string $phone, string $code): void
    {
        throw new RuntimeException('SMS gateway is not configured; customer OTP login is unavailable.');
    }
}
