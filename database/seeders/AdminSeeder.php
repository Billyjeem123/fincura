<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $configuredPassword = env('SUPER_ADMIN_INITIAL_PASSWORD');

        if (empty($configuredPassword)) {
            if (app()->environment('production')) {
                $configuredPassword = Str::password(20);
                $this->command?->warn('SUPER_ADMIN_INITIAL_PASSWORD is not set in .env; generated a random 20-character password. Set SUPER_ADMIN_INITIAL_PASSWORD or reset via CLI.');
            } else {
                $configuredPassword = 'ChangeMe@123!';
            }
        }

        Admin::updateOrCreate(
            ['email' => env('SUPER_ADMIN_EMAIL', 'superadmin@gmail.com')],
            [
                'first_name' => 'Super',
                'last_name' => 'Admin',
                'password' => Hash::make($configuredPassword),
                'role' => 'super-admin',
                'is_active' => true,
                'email_verified_at' => now(),
                'remember_token' => Str::random(10),
            ]
        );
    }
}
