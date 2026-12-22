<?php

namespace App\Modules\Customers;

use App\Modules\Customers\Models\CustomerOtp;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * One-time codes for phone-first customer login: 6 digits,
 * stored hashed, 5-minute expiry, 5 attempts, single use.
 *
 * Corrective pass: verification is atomic — the OTP row is
 * locked while attempts are counted and the code is consumed,
 * so parallel guesses cannot bypass the attempt cap and one
 * code can never be consumed twice. Issuing a replacement
 * invalidates every earlier unconsumed code for the phone.
 */
class OtpService
{
    public const EXPIRY_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private OtpSender $sender) {}

    public function issue(int $tenantId, string $phone, string $purpose = 'login'): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($tenantId, $phone, $purpose, $code) {
            // A replacement code invalidates all earlier ones.
            CustomerOtp::query()
                ->where('tenant_id', $tenantId)
                ->where('phone', $phone)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->lockForUpdate()
                ->update(['consumed_at' => now()]);

            CustomerOtp::create([
                'tenant_id' => $tenantId,
                'phone' => $phone,
                'code_hash' => Hash::make($code),
                'purpose' => $purpose,
                'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
            ]);
        });

        $this->sender->send($phone, $code);
    }

    public function verify(int $tenantId, string $phone, string $code, string $purpose = 'login'): bool
    {
        return DB::transaction(function () use ($tenantId, $phone, $code, $purpose) {
            $otp = CustomerOtp::query()
                ->where('tenant_id', $tenantId)
                ->where('phone', $phone)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($otp === null || Carbon::parse((string) $otp->expires_at)->isPast() || $otp->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }

            $otp->forceFill(['attempts' => $otp->attempts + 1])->save();

            if (! Hash::check($code, $otp->code_hash)) {
                return false;
            }

            // Conditional consume under the row lock: exactly one
            // concurrent verification can win.
            $consumed = CustomerOtp::query()
                ->whereKey($otp->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return $consumed === 1;
        });
    }
}
