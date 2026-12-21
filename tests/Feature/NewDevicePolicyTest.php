<?php

namespace Tests\Feature;

use App\Mail\NewDeviceVerificationMail;
use App\Models\Admin;
use App\Models\Settings;
use App\Models\Tier;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NewDevicePolicyTest extends TestCase
{
    use DatabaseTransactions;

    protected Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->admin = Admin::create([
            'first_name' => 'Policy',
            'last_name'  => 'Admin',
            'email'      => 'policy_admin_' . uniqid() . '@example.com',
            'password'   => Hash::make('AdminPass123!'),
            'role'       => 'super-admin',
            'is_active'  => true,
        ]);
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'admin']);
        $this->admin->assignRole('super-admin');

        Tier::updateOrCreate(
            ['name' => 'tier_2'],
            ['daily_limit' => 500000, 'wallet_balance' => 1000000]
        );
    }

    private function createUser(): User
    {
        $user = User::create([
            'first_name'            => 'Device',
            'last_name'             => 'Tester',
            'username'              => 'dev_u_' . uniqid(),
            'email'                 => 'dev_u_' . uniqid() . '@example.com',
            'phone'                 => '0805' . random_int(1000000, 9999999),
            'password'              => Hash::make('Password123!'),
            'pin'                   => Hash::make('1234'),
            'role'                  => 'user',
            'kyc_status'            => 'verified',
            'kyc_type'              => 'bvn',
            'is_active'             => true,
            'is_ban'                => false,
            'is_account_restricted' => false,
            'account_level'         => 'tier_2',
        ]);

        Wallet::create([
            'user_id' => $user->id,
            'amount'  => '100000.00',
            'status'  => 'active',
        ]);

        return $user;
    }

    public function test_admin_can_toggle_and_configure_dynamic_new_device_policy_and_enforce_limit(): void
    {
        // Guest is rejected
        $this->post(route('admin.settings.new-device-policy'), [
            'new_device_policy_enabled' => '1',
            'new_device_limit'          => '25000',
        ])->assertRedirect();

        // Admin enables policy with ₦25,000.00 limit
        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.settings.new-device-policy'), [
                'new_device_policy_enabled' => '1',
                'new_device_limit'          => '25000',
            ])
            ->assertRedirect();

        $this->assertSame('1', Settings::get('new_device_policy_enabled'));
        $this->assertSame('25000.00', Settings::get('new_device_limit'));

        $user = $this->createUser();

        // Login from unrecognized device triggers NewDeviceVerificationMail with dynamic ₦25,000.00
        $this->postJson('/api/auth/login', [
            'email_or_username' => $user->email,
            'password'          => 'Password123!',
            'device_id'         => 'brand-new-device-001',
        ])->assertStatus(200);

        Mail::assertSent(NewDeviceVerificationMail::class, function (NewDeviceVerificationMail $mail) {
            return (float) ($mail->deviceInfo['amount'] ?? 0) === 25000.0
                && ($mail->deviceInfo['policy_enabled'] ?? false) === true;
        });

        // Spend within ₦25,000.00 is allowed
        [$allowed] = TransactionLog::checkLimits($user->fresh(), 20000.00);
        $this->assertTrue($allowed);

        // Spend exceeding ₦25,000.00 is blocked
        [$blocked, $blockMsg] = TransactionLog::checkLimits($user->fresh(), 26000.00);
        $this->assertFalse($blocked);
        $this->assertStringContainsString('25,000', (string) $blockMsg);

        // Admin disables policy -> ₦26,000.00 is now allowed and new device login sends no email
        Mail::fake();
        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.settings.new-device-policy'), [
                'new_device_policy_enabled' => '0',
                'new_device_limit'          => '25000',
            ])
            ->assertRedirect();

        [$allowedWhenOff] = TransactionLog::checkLimits($user->fresh(), 26000.00);
        $this->assertTrue($allowedWhenOff);

        $this->postJson('/api/auth/login', [
            'email_or_username' => $user->email,
            'password'          => 'Password123!',
            'device_id'         => 'another-new-device-002',
        ])->assertStatus(200);

        Mail::assertNotSent(NewDeviceVerificationMail::class);
    }
}
