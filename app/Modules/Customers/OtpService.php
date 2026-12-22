<?php

namespace App\Modules\Customers;

use App\Modules\Customers\Models\CustomerOtp;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * One-time codes for phone-first customer login: 6 digits,
 * stored hashed, 5-minute expiry, 5 attempts, single use.
 */
class OtpService
{
    public const EXPIRY_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private OtpSender $sender) {}

    public function issue(int $tenantId, string $phone, string $purpose = 'login'): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        CustomerOtp::create([
            'tenant_id' => $tenantId,
            'phone' => $phone,
            'code_hash' => Hash::make($code),
            'purpose' => $purpose,
            'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
        ]);

        $this->sender->send($phone, $code);
    }

    public function verify(int $tenantId, string $phone, string $code, string $purpose = 'login'): bool
    {
        $otp = CustomerOtp::query()
            ->where('tenant_id', $tenantId)
            ->where('phone', $phone)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if ($otp === null || Carbon::parse((string) $otp->expires_at)->isPast() || $otp->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }

        $otp->increment('attempts');

        if (! Hash::check($code, $otp->code_hash)) {
            return false;
        }

        $otp->forceFill(['consumed_at' => now()])->save();

        return true;
    }
}
