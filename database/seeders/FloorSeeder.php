<?php

namespace Database\Seeders;

use App\Modules\Floor\Models\DiningTable;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\Models\TenantSetting;
use Illuminate\Database\Seeder;

/** Demo dining tables for every seeded branch. */
class FloorSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Tenant::query()->with('branches')->get() as $tenant) {
            // Demo tenant: QR guests may open their own table session.
            // Production default stays staff-opened (setting off).
            TenantSetting::updateOrCreate(
                ['tenant_id' => $tenant->id, 'branch_id' => null, 'key' => 'qr_auto_open_sessions'],
                ['value' => ['v' => true]],
            );
            foreach ($tenant->branches as $branch) {
                foreach (range(1, 8) as $i) {
                    $table = DiningTable::firstOrCreate(
                        ['branch_id' => $branch->id, 'name' => 'T'.$i],
                        [
                            'tenant_id' => $tenant->id,
                            'zone' => $i <= 4 ? 'Main hall' : 'Window',
                            'seats' => $i % 3 === 0 ? 6 : 4,
                            'pos_x' => (($i - 1) % 4) * 25 + 5,
                            'pos_y' => $i <= 4 ? 10 : 55,
                        ],
                    );
                    // Deterministic demo QR token so the portfolio demo link
                    // works out of the box: /t/{tenant}/{table}?k=demo-t{i}
                    if ($table->qr_token_hash === null) {
                        $table->forceFill(['qr_token_hash' => hash('sha256', 'demo-t'.$i)])->save();
                    }
                }
            }
        }
    }
}
