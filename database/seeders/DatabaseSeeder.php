<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Complete demo dataset: foundation (tenants, branches, staff),
 * menu, floor tables and the published public-website content, so
 * `php artisan migrate:fresh --seed` produces a working restaurant
 * with a live public site at /r/dhaka-darbar.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            FoundationSeeder::class,
            MenuSeeder::class,
            FloorSeeder::class,
            CmsDemoSeeder::class,
        ]);
    }
}
