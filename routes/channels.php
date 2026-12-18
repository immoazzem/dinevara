<?php

use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Ordering\QrGuestBinding;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

/**
 * Staff realtime channel per tenant+branch (P2B-03): an active
 * membership of that tenant, scoped to the branch when the membership
 * is branch-bound.
 */
Broadcast::channel('tenant.{tenantId}.branch.{branchId}', function ($user, $tenantId, $branchId) {
    $tenantId = (int) $tenantId;
    $branchId = (int) $branchId;
    if (! $user) {
        return false;
    }

    $membership = TenantMembership::withoutTenantScope()
        ->where('tenant_id', $tenantId)
        ->where('user_id', $user->id)
        ->where('status', 'active')
        ->first();

    if (! $membership) {
        return false;
    }

    return $membership->branch_id === null || (int) $membership->branch_id === $branchId;
});

/**
 * Guest tracking channel: the browser session must be bound to
 * exactly this dining session under the table's current QR token
 * generation, and the session must still be active. Token rotation,
 * transfer, merge and closure all revoke the channel (Phase 2B
 * corrective pass). No staff account is involved.
 */
Broadcast::channel('qr-session.{sessionId}', function (?User $user, $sessionId) {
    $sessionId = (int) $sessionId;
    $session = TableSession::withoutTenantScope()->find($sessionId);

    if (! $session) {
        return false;
    }

    return QrGuestBinding::authorizesSession((int) $session->tenant_id, $sessionId);
}, ['guards' => ['web', 'qr-guest']]);
