<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        DB::table('model_has_permissions')->truncate();
        DB::table('role_has_permissions')->truncate();
        DB::table('permissions')->truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        $permissions = [
           'view all users',
            'manage user roles',
            'manage kyc',
            'view kyc',
            'view user activity logs',
            'manage account deletions',
            'view all transactions',
            'view pending transactions',
            'view wallet overview',
            'view revenues',
            'view wallet funding',
            'manage virtual cards',
            'manage naira cards',
            'manage gift-cards',
            'manage esim',
            'view fraudulent transaction reports',
            'send announcements',
            'view notifications',
            'view rewards',
            'manage settings',
            'view transaction analytics',
            'manage flights',
            'manage fx conversions',
            'manage airtime to cash',
            'manage migrations',
            'manage banners',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        $this->command->info('Permissions seeded successfully.');
    }

}
