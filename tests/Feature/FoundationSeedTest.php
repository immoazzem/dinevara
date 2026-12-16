<?php

use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use Database\Seeders\FoundationSeeder;

test('foundation seed creates two isolated demo tenants with approved defaults', function () {
    $this->seed(FoundationSeeder::class);

    expect(Tenant::count())->toBe(2)
        ->and(User::where('is_platform_admin', true)->exists())->toBeTrue();

    $darbar = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    $kitchen = Tenant::where('slug', 'chawkbazar-kitchen')->firstOrFail();

    // Overlapping branch slug "main" exists once per tenant.
    expect(Branch::withoutTenantScope()->where('slug', 'main')->count())->toBe(2);

    // Section 21.2 decisions: Bengali default, 04:00 cut-off, staff-opened QR,
    // loyalty 1 pt per 100 BDT, 100 pts = 50 BDT.
    expect($darbar->default_locale)->toBe('bn')
        ->and($darbar->setting('business_day.cutoff'))->toBe(['04:00'])
        ->and($darbar->setting('qr.session_opening'))->toBe(['staff'])
        ->and($kitchen->setting('loyalty.earn_points_per_100_bdt'))->toBe([1])
        ->and($kitchen->setting('loyalty.redeem_100_points_bdt'))->toBe([50]);
});
