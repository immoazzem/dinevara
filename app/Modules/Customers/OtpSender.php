<?php

namespace App\Modules\Customers;

/**
 * Delivers a one-time code to a customer's phone. The default
 * binding writes to the application log (no SMS provider is
 * configured in v1); a real SMS gateway binds here later without
 * touching the auth flow.
 */
interface OtpSender
{
    public function send(string $phone, string $code): void;
}
