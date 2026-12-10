<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database: php artisan db:seed.
     *
     * Only what a fresh install needs: the dashboard's first admin. The
     * demo card seeders (LoyaltyCardHistorySeeder, ExpiredLoyaltyCardSeeder)
     * are run by hand with --class.
     */
    public function run(): void
    {
        $this->call(LoyaltyAdminSeeder::class);
    }
}
