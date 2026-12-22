<?php

namespace App\Modules\Customers;

use Illuminate\Support\Facades\Log;

class LogOtpSender implements OtpSender
{
    public function send(string $phone, string $code): void
    {
        // The code itself is logged only in debug environments
        // (local demo), never in production.
        Log::info('Customer OTP issued', [
            'phone' => $phone,
            'code' => config('app.debug') ? $code : '******',
        ]);
    }
}
