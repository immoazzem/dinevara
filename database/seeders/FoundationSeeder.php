<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Phase 0 foundation seed: platform admin + TWO demo tenants.
 *
 * The two tenants deliberately share branch slugs ("main") and settings
 * keys so tenant-isolation tests run against overlapping data. Menu,
 * order and service demo data belong to later phases and must not be
 * seeded here (v3.1 seeder-dependency correction).
 */
class FoundationSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'platform@dinevara.test'],
            ['name' => 'Platform Admin', 'password' => Hash::make('password'), 'is_platform_admin' => true],
        );

        $this->seedTenant(
            name: 'Dhaka Darbar',
            slug: 'dhaka-darbar',
            ownerEmail: 'owner@dhaka-darbar.test',
        );

        $this->seedTenant(
            name: 'Chawkbazar Kitchen',
            slug: 'chawkbazar-kitchen',
            ownerEmail: 'owner@chawkbazar-kitchen.test',
        );
    }

    private function seedTenant(string $name, string $slug, string $ownerEmail): void
    {
        $tenant = Tenant::updateOrCreate(
            ['slug' => $slug],
            ['name' => $name, 'status' => 'active', 'default_locale' => 'bn', 'timezone' => 'Asia/Dhaka', 'currency' => 'BDT'],
        );

        $branch = Branch::withoutTenantScope()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'slug' => 'main'],
            ['name' => 'Main Branch', 'business_day_cutoff' => '04:00:00', 'is_active' => true],
        );

        $owner = User::updateOrCreate(
            ['email' => $ownerEmail],
            ['name' => $name.' Owner', 'password' => Hash::make('password')],
        );

        TenantMembership::withoutTenantScope()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'user_id' => $owner->id],
            ['branch_id' => $branch->id, 'role' => 'owner', 'status' => 'active', 'joined_at' => now()],
        );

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
