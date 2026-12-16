<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Phase 0 seeds foundation data only. Feature seeders (menu,
        // orders, demo service) arrive with their phases.
        $this->call(FoundationSeeder::class);
    }
}
