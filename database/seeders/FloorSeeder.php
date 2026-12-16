<?php

namespace Database\Seeders;

use App\Modules\Floor\Models\DiningTable;
use App\Modules\Platform\Models\Tenant;
use Illuminate\Database\Seeder;

/** Demo dining tables for every seeded branch. */
class FloorSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Tenant::query()->with('branches')->get() as $tenant) {
            foreach ($tenant->branches as $branch) {
                foreach (range(1, 8) as $i) {
                    DiningTable::firstOrCreate(
                        ['branch_id' => $branch->id, 'name' => 'T'.$i],
                        [
                            'tenant_id' => $tenant->id,
                            'zone' => $i <= 4 ? 'Main hall' : 'Window',
                            'seats' => $i % 3 === 0 ? 6 : 4,
                        ],
                    );
                }
            }
        }
    }
}
