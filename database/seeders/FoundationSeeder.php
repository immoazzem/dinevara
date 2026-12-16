<?php

namespace Database\Seeders;

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\Models\TenantSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Phase 0 foundation seed: platform admin + TWO demo tenants.
 *
 * The two tenants deliberately share branch slugs ("main") and settings
 * keys so tenant-isolation tests run against overlapping data. Each tenant
 * gets one staff user per role with a demo PIN (owner 1001, manager 1002,
 * cashier 1003, waiter 1004, kitchen 1005, accountant 1006; password
 * "password") so login, PIN switch and the role matrix can be exercised.
 * Dhaka Darbar also gets a second branch ("banani") for branch-assignment
 * tests. Menu, order and service demo data belong to later phases and
 * must not be seeded here (v3.1 seeder-dependency correction).
 */
class FoundationSeeder extends Seeder
{
    /** Demo PINs per role (local/demo only; never production credentials). */
    public const DEMO_PINS = [
        'owner' => '1001',
        'manager' => '1002',
        'cashier' => '1003',
        'waiter' => '1004',
        'kitchen' => '1005',
        'accountant' => '1006',
    ];

    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'platform@dinevara.test'],
            ['name' => 'Platform Admin', 'password' => Hash::make('password'), 'is_platform_admin' => true],
        );

        $this->seedTenant(
            name: 'Dhaka Darbar',
            slug: 'dhaka-darbar',
            secondBranch: true,
        );

        $this->seedTenant(
            name: 'Chawkbazar Kitchen',
            slug: 'chawkbazar-kitchen',
            secondBranch: false,
        );
    }

    private function seedTenant(string $name, string $slug, bool $secondBranch): void
    {
        $tenant = Tenant::updateOrCreate(
            ['slug' => $slug],
            ['name' => $name, 'status' => 'active', 'default_locale' => 'bn', 'timezone' => 'Asia/Dhaka', 'currency' => 'BDT'],
        );

        $main = Branch::withoutTenantScope()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'slug' => 'main'],
            ['name' => 'Main Branch', 'business_day_cutoff' => '04:00:00', 'is_active' => true],
        );

        if ($secondBranch) {
            Branch::withoutTenantScope()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'slug' => 'banani'],
                ['name' => 'Banani Branch', 'business_day_cutoff' => '04:00:00', 'is_active' => true],
            );
        }

        foreach (self::DEMO_PINS as $role => $pin) {
            $user = User::updateOrCreate(
                ['email' => "{$role}@{$slug}.test"],
                ['name' => $name.' '.ucfirst($role), 'password' => Hash::make('password')],
            );

            $membership = TenantMembership::withoutTenantScope()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'user_id' => $user->id],
                [
                    // Cashier/waiter/kitchen are pinned to the main branch;
                    // owner/manager/accountant cover all branches.
                    'branch_id' => in_array($role, ['cashier', 'waiter', 'kitchen'], true) ? $main->id : null,
                    'role' => $role,
                    'status' => 'active',
                    'joined_at' => now(),
                ],
            );

            $membership->setPin($pin);
            $membership->save();
        }

        foreach ([
            'locale.default' => ['bn'],
            'locale.toggle_enabled' => [true],
            'business_day.cutoff' => ['04:00'],
            'qr.session_opening' => ['staff'],
            'loyalty.earn_points_per_100_bdt' => [1],
            'loyalty.redeem_100_points_bdt' => [50],
        ] as $key => $value) {
            TenantSetting::withoutTenantScope()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'branch_id' => null, 'key' => $key],
                ['value' => $value],
            );
        }
    }
}
