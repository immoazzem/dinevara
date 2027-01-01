<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Models\TenantMembership;

/**
 * The Phase 0 role matrix (specification section 10), enforced through
 * Laravel gates. Each ability lists the membership roles allowed to use it.
 * Branch assignment further restricts branch-scoped abilities.
 */
class RolePermissions
{
    /** @var array<string, list<string>> */
    public const MATRIX = [
        'tenant.settings.view' => ['owner', 'manager'],
        'tenant.settings.manage' => ['owner'],
        'staff.view' => ['owner', 'manager'],
        'staff.manage' => ['owner', 'manager'],
        'menu.view' => ['owner', 'manager', 'cashier', 'waiter', 'kitchen'],
        'menu.edit' => ['owner', 'manager'],
        'menu.86' => ['owner', 'manager', 'kitchen'],
        'floor.session' => ['owner', 'manager', 'cashier', 'waiter'],
        'order.place' => ['owner', 'manager', 'cashier', 'waiter'],
        'billing.view' => ['owner', 'manager', 'cashier', 'accountant'],
        'billing.charge' => ['owner', 'manager', 'cashier'],
        // Spec section 10: cash session open/count for
        // cashiers; close-out, non-sale movements and the
        // Z-report are restricted financial controls.
        'cash.open' => ['owner', 'manager', 'cashier'],
        'cash.count' => ['owner', 'manager', 'cashier'],
        'cash.close' => ['owner', 'manager'],
        'cash.movements' => ['owner', 'manager'],
        'cash.zreport' => ['owner', 'manager', 'accountant'],
        'kitchen.view' => ['owner', 'manager', 'kitchen'],
        'kitchen.operate' => ['owner', 'manager', 'kitchen'],
        'reports.view' => ['owner', 'manager', 'accountant'],
        'cms.edit' => ['owner', 'manager'],
        'delivery.zones.manage' => ['owner', 'manager'],
        'reviews.moderate' => ['owner', 'manager'],
        // Phase 3 plan 10.4.
        'inventory.view' => ['owner', 'manager', 'cashier', 'kitchen', 'accountant'],
        'inventory.recipes.manage' => ['owner', 'manager'],
        // Plan 10.4: receiving stock (incl. manual/opening batches
        // in P3-02a) is a purchasing receipt. Cashier recording is
        // config-gated default-off in the plan, so cashier/kitchen
        // are absent here; inventory.movements.record (waste) must
        // never mint valued stock.
        'purchasing.receipts.record' => ['owner', 'manager'],
        // Plan 10.4: purchasing orders/suppliers owner/manager;
        // accountant read-only purchasing visibility.
        'purchasing.view' => ['owner', 'manager', 'accountant'],
        'purchasing.orders.manage' => ['owner', 'manager'],
        // Plan 10.4: waste/spoilage recording within the BDT 500
        // operational threshold; above it inventory.writeoff
        // (manager to the BDT 5,000 ceiling, owner above).
        'inventory.movements.record' => ['owner', 'manager', 'cashier', 'kitchen'],
        'inventory.writeoff' => ['owner', 'manager'],
        // Plan 4.3 reorder points are branch inventory policy:
        // owner/manager only, like recipes/transfers.
        'inventory.alerts.manage' => ['owner', 'manager'],
        // Plan 10.4: counting is operational (cashier/kitchen
        // included, ADR-0012); adjustment approval is not.
        'inventory.counts.record' => ['owner', 'manager', 'cashier', 'kitchen'],
        'inventory.counts.approve' => ['owner', 'manager'],
        // Plan 10.4: branch transfers move valued stock between
        // branches; owner/manager only.
        'inventory.transfers.manage' => ['owner', 'manager'],
        // Plan 10.4 food-cost milestone: owner/manager plus
        // accountant read-only. Closing a period writes cost
        // snapshots, so the service additionally refuses
        // accountant closes.
        'reports.foodcost.view' => ['owner', 'manager', 'accountant'],
        // Plan 7/10.4 advanced billing: cashier and above may
        // request a refund and execute an approved one; approval
        // is owner/manager only (manager to the cumulative
        // BDT 2,000 related-refund ceiling, owner above it).
        // Cashiers never approve.
        'billing.refunds.request' => ['owner', 'manager', 'cashier'],
        'billing.refunds.approve' => ['owner', 'manager'],
        'billing.refunds.pay' => ['owner', 'manager', 'cashier'],
        // Plan 7/10.4: customer credit ledger is owner/manager;
        // outstanding follow-up reminders are operational
        // (cashier and above); write-off is owner-only.
        'billing.credits.manage' => ['owner', 'manager'],
        'billing.outstanding.manage' => ['owner', 'manager', 'cashier'],
        'billing.writeoff' => ['owner'],
        // Plan 9/10.4 staff operations: shift scheduling is
        // owner/manager; clock-in/out is self-service for any
        // active member and needs no ability row.
        'staff.shifts.manage' => ['owner', 'manager'],
    ];

    public static function allows(?TenantMembership $membership, string $ability): bool
    {
        if ($membership === null || $membership->status !== 'active') {
            return false;
        }

        return in_array($membership->role, self::MATRIX[$ability] ?? [], true);
    }

    /** @return list<string> */
    public static function abilitiesFor(string $role): array
    {
        return array_keys(array_filter(
            self::MATRIX,
            fn (array $roles) => in_array($role, $roles, true),
        ));
    }
}
