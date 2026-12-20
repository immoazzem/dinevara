<?php

namespace App\Modules\Customers;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Development-only OTP sender. Refuses to run in production so a
 * misconfigured binding can never leak codes into logs.
 */
class LogOtpSender implements OtpSender
{
    public function send(string $phone, string $code): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('LogOtpSender must not be used in production.');
        }

        // The code itself is logged only in debug environments
        // (local demo), never in production.
        Log::info('Customer OTP issued', [
            'phone' => $phone,
            'code' => config('app.debug') ? $code : '******',
        ]);
    }
}
