<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UserSoftDeleteAndLoginBlockTest extends TestCase
{
    use DatabaseTransactions;

    protected Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->admin = Admin::create([
            'first_name' => 'Super',
            'last_name'  => 'Admin',
            'email'      => 'sec_admin_' . uniqid() . '@example.com',
            'password'   => Hash::make('AdminPass123!'),
            'role'       => 'super-admin',
            'is_active'  => true,
        ]);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'admin']);
        $this->admin->assignRole('super-admin');
    }

    private function createActiveUserWithWallet(): User
    {
        $user = User::create([
            'first_name'            => 'Target',
            'last_name'             => 'Customer',
            'username'              => 'target_' . uniqid(),
            'email'                 => 'target_' . uniqid() . '@example.com',
            'phone'                 => '0806' . random_int(1000000, 9999999),
            'password'              => Hash::make('Password123!'),
            'pin'                   => Hash::make('1234'),
            'role'                  => 'user',
            'kyc_status'            => 'verified',
            'kyc_type'              => 'bvn',
            'is_active'             => true,
            'is_ban'                => false,
            'is_account_restricted' => false,
            'account_level'         => 'tier_2',
            'device_token'          => 'fcm-tok-' . uniqid(),
        ]);

        Wallet::create([
            'user_id' => $user->id,
            'amount'  => '5000.00',
            'status'  => 'active',
        ]);

        return $user;
    }

    public function test_guest_cannot_access_deleted_users_or_soft_delete_or_restore_endpoints(): void
    {
        $user = $this->createActiveUserWithWallet();

        $this->get(route('admin.users.deleted'))->assertRedirect();
        $this->get(route('admin.users.deleted.data'))->assertRedirect();
        $this->delete(route('admin.users.soft-delete', $user->id))->assertRedirect();
        $this->post(route('admin.users.restore', $user->id))->assertRedirect();

        $this->assertNull($user->fresh()->deleted_at);
    }

    public function test_admin_soft_delete_blocks_logins_revokes_tokens_lists_in_deleted_users_and_restore_reenables(): void
    {
        $user = $this->createActiveUserWithWallet();
        $bearerToken = $user->createToken('mobile')->plainTextToken;

        // Verify bearer token works before soft-delete
        $this->withHeader('Authorization', 'Bearer ' . $bearerToken)
            ->getJson('/api/user')
            ->assertStatus(200);

        // 1. Admin soft-deletes the user
        $this->actingAs($this->admin, 'admin')
            ->delete(route('admin.users.soft-delete', $user->id))
            ->assertRedirect(route('admin.users.deleted'));

        // Record still exists via withTrashed(), deleted_at set, wallet locked, tokens wiped
        $trashed = User::withTrashed()->with('wallet')->findOrFail($user->id);
        $this->assertNotNull($trashed->deleted_at);
        $this->assertFalse((bool) $trashed->is_active);
        $this->assertNull($trashed->device_token);
        $this->assertSame('locked', $trashed->wallet->status);
        $this->assertSame(0, $trashed->tokens()->count());

        // 2. Listed in /deleted-users/data
        $dtResponse = $this->actingAs($this->admin, 'admin')
            ->getJson(route('admin.users.deleted.data'))
            ->assertStatus(200);
        $this->assertStringContainsString($user->email, $dtResponse->getContent());

        // 3. Wrong password returns 401 (no account-status enumeration)
        $this->postJson('/api/auth/login', [
            'email_or_username' => $user->email,
            'password'          => 'WrongPass!',
            'device_id'         => 'test-device-1',
        ])->assertStatus(401);

        // 4. Valid password login returns 403 (blocked)
        $this->postJson('/api/auth/login', [
            'email_or_username' => $user->email,
            'password'          => 'Password123!',
            'device_id'         => 'test-device-1',
        ])->assertStatus(403);

        // 5. Valid PIN login returns 403 (blocked)
        $this->postJson('/api/auth/login-pin', [
            'email'        => $user->email,
            'pin'          => '1234',
            'device_token' => 'new-fcm-tok',
        ])->assertStatus(403);

        // 6. Previously issued bearer token is rejected (401) on a fresh request
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $bearerToken)
            ->getJson('/api/user')
            ->assertStatus(401);

        // 7. Admin restores the user -> login succeeds again (200)
        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.users.restore', $user->id))
            ->assertRedirect();

        $restored = User::with('wallet')->findOrFail($user->id);
        $this->assertNull($restored->deleted_at);
        $this->assertTrue((bool) $restored->is_active);
        $this->assertSame('active', $restored->wallet->status);

        $this->postJson('/api/auth/login', [
            'email_or_username' => $user->email,
            'password'          => 'Password123!',
            'device_id'         => 'test-device-1',
        ])->assertStatus(200);
    }

    public function test_admin_suspend_and_ban_revoke_tokens_block_logins_and_reject_fresh_tokens_at_api_middleware(): void
    {
        // --- SUSPEND (toggleRestrict) ---
        $suspendedUser = $this->createActiveUserWithWallet();
        $oldSuspendToken = $suspendedUser->createToken('mobile')->plainTextToken;

        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.users.toggle-restrict', $suspendedUser->id))
            ->assertRedirect();

        $this->assertTrue((bool) $suspendedUser->fresh()->is_account_restricted);
        $this->assertSame(0, $suspendedUser->tokens()->count());
        $this->assertSame('locked', $suspendedUser->wallet->fresh()->status);

        $this->postJson('/api/auth/login', [
            'email_or_username' => $suspendedUser->email,
            'password'          => 'Password123!',
            'device_id'         => 'test-device-1',
        ])->assertStatus(403);

        $this->postJson('/api/auth/login-pin', [
            'email'        => $suspendedUser->email,
            'pin'          => '1234',
            'device_token' => 'fcm-1',
        ])->assertStatus(403);

        // Even a freshly minted token is rejected at the real Authenticate middleware (403) and revoked
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $freshSuspendToken = $suspendedUser->createToken('fresh')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $freshSuspendToken)
            ->getJson('/api/user')
            ->assertStatus(403);
        $this->assertSame(0, $suspendedUser->tokens()->count());

        // --- BAN (toggleBan) ---
        $bannedUser = $this->createActiveUserWithWallet();
        $bannedUser->createToken('mobile');

        $this->actingAs($this->admin, 'admin')
            ->post(route('admin.users.toggle-ban', $bannedUser->id))
            ->assertRedirect();

        $this->assertTrue((bool) $bannedUser->fresh()->is_ban);
        $this->assertSame(0, $bannedUser->tokens()->count());
        $this->assertSame('locked', $bannedUser->wallet->fresh()->status);

        $this->postJson('/api/auth/login', [
            'email_or_username' => $bannedUser->email,
            'password'          => 'Password123!',
            'device_id'         => 'test-device-1',
        ])->assertStatus(403);

        $this->postJson('/api/auth/login-pin', [
            'email'        => $bannedUser->email,
            'pin'          => '1234',
            'device_token' => 'fcm-2',
        ])->assertStatus(403);

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $freshBanToken = $bannedUser->createToken('fresh-ban')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $freshBanToken)
            ->getJson('/api/user')
            ->assertStatus(403);
        $this->assertSame(0, $bannedUser->tokens()->count());
    }
}
