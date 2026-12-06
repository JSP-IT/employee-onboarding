<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Adds the fictional demo data (see DemoDataSeeder). Run with "php artisan db:seed" or, in Docker, by setting
     * SEED_DEMO_DATA=true. Not meant for a production database.
     */
    public function run(): void
    {
        $this->call(DemoDataSeeder::class);
    }
}
