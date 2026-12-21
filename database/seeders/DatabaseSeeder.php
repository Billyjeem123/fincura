<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    // database/seeders/DatabaseSeeder.php

    public function run(): void
    {
        $this->call([
            AdminSeeder::class,
//            AirportSeeder::class,
            NetworkProviderSeeder::class,
            PermissionSeeder::class,
            TierSeeder::class,
            RoleSeeder::class,
            TransactionFeeSeeder::class,
            EpinRateSeeder::class,
            EpinProviderSeeder::class
        ]);
    }

}
