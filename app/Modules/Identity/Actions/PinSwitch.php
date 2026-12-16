<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Support\OutboxRecorder;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * PIN fast-switch: on a shared terminal a signed-in device can switch the
 * acting staff membership by entering that membership's PIN. The switch is
 * audited through the domain-event outbox.
 */
class PinSwitch
{
    public function __construct(private readonly OutboxRecorder $outbox) {}

    public function execute(User $deviceUser, int $membershipId, string $pin): TenantMembership
    {
        $membership = TenantMembership::query()
            ->withoutTenantScope()
            ->whereKey($membershipId)
            ->where('status', 'active')
            ->first();

        if (! $membership || ! $membership->verifyPin($pin)) {
            Log::warning('identity.pin_switch.failed', [
                'device_user_id' => $deviceUser->id,
                'membership_id' => $membershipId,
            ]);

            throw ValidationException::withMessages([
                'pin' => 'That PIN does not match. Try again.',
            ]);
        }

        session([
            'tenant_id' => $membership->tenant_id,
            'acting_membership_id' => $membership->id,
        ]);

        $this->outbox->record('identity.pin_switch', 'tenant_membership', $membership->id, [
            'device_user_id' => $deviceUser->id,
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
            'role' => $membership->role,
        ]);

        return $membership;
    }
}
