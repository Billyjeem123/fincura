<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TransactionLogSensitiveDataRedactionTest extends TestCase
{
    use DatabaseTransactions;

    protected Admin $admin;
    protected User $user;
    protected Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Admin::create([
            'first_name' => 'Sec',
            'last_name'  => 'Admin',
            'email'      => 'sec_pin_admin_' . uniqid() . '@example.com',
            'password'   => Hash::make('AdminPass123!'),
            'role'       => 'super-admin',
            'is_active'  => true,
        ]);
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'admin']);
        $this->admin->assignRole('super-admin');

        $this->user = User::create([
            'first_name'    => 'Pin',
            'last_name'     => 'User',
            'username'      => 'pin_u_' . uniqid(),
            'email'         => 'pin_u_' . uniqid() . '@example.com',
            'phone'         => '0804' . random_int(1000000, 9999999),
            'password'      => Hash::make('Password123!'),
            'pin'           => Hash::make('1234'),
            'role'          => 'user',
            'kyc_status'    => 'verified',
            'kyc_type'      => 'bvn',
            'is_active'     => true,
            'account_level' => 'tier_2',
        ]);

        $this->wallet = Wallet::create([
            'user_id' => $this->user->id,
            'amount'  => '50000.00',
            'status'  => 'active',
        ]);
    }

    public function test_create_and_create_transaction_strip_secrets_from_payload_while_preserving_provider_response(): void
    {
        // 1. TransactionLog::create() with top-level & nested secrets + gift card PIN in provider_response
        $tx1 = TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '5000.00',
            'charges'               => '0.00',
            'amount_before'         => '50000.00',
            'amount_after'          => '45000.00',
            'status'                => 'successful',
            'category'              => 'giftcard',
            'service_type'          => 'giftcard',
            'provider'              => 'reloadly',
            'transaction_reference' => 'GC-SEC-' . uniqid(),
            'payload'               => [
                'phone'           => '08012345678',
                'plan'            => 'MTN-1GB',
                'transaction_pin' => '9876',
                'pin'             => '4321',
                'password'        => 'SuperSecretPass!',
                'nested'          => [
                    'accountNumber' => '0123456789',
                    'cvv'           => '777',
                    'card_pin'      => '5555',
                    'Secret_Key'    => 'sk_live_secret',
                ],
            ],
            'provider_response'     => [
                'status' => 'delivered',
                'pin'    => 'GIFTCARD-PIN-9988',
                'serial' => 'SN-123456',
            ],
        ]);

        $rawPayload1 = (string) DB::table('transaction_logs')->where('id', $tx1->id)->value('payload');
        $rawProvider1 = (string) DB::table('transaction_logs')->where('id', $tx1->id)->value('provider_response');

        // Secrets MUST be stripped from raw DB payload
        $this->assertStringNotContainsString('transaction_pin', $rawPayload1);
        $this->assertStringNotContainsString('9876', $rawPayload1);
        $this->assertStringNotContainsString('4321', $rawPayload1);
        $this->assertStringNotContainsString('SuperSecretPass!', $rawPayload1);
        $this->assertStringNotContainsString('777', $rawPayload1);
        $this->assertStringNotContainsString('5555', $rawPayload1);
        $this->assertStringNotContainsString('sk_live_secret', $rawPayload1);

        // Legitimate fields MUST remain intact
        $this->assertStringContainsString('08012345678', $rawPayload1);
        $this->assertStringContainsString('MTN-1GB', $rawPayload1);
        $this->assertStringContainsString('0123456789', $rawPayload1);

        // provider_response (including customer gift card PIN) MUST remain completely untouched
        $this->assertStringContainsString('GIFTCARD-PIN-9988', $rawProvider1);
        $this->assertStringContainsString('SN-123456', $rawProvider1);

        // 2. TransactionLog::create_transaction() helper also strips secrets
        $created = TransactionLog::create_transaction([
            'user_id'         => $this->user->id,
            'wallet_id'       => $this->wallet->id,
            'service_type'    => 'airtime',
            'amount'          => 1000,
            'charges'         => 0,
            'amount_before'   => 45000,
            'amount_after'    => 44000,
            'status'          => 'successful',
            'provider'        => 'vtpass',
            'type'            => 'debit',
            'phone'           => '08099887766',
            'transaction_pin' => '1122',
            'pin'             => '3344',
        ]);

        $rawPayload2 = (string) DB::table('transaction_logs')
            ->where('id', $created['transaction_id'])
            ->value('payload');

        $this->assertStringNotContainsString('transaction_pin', $rawPayload2);
        $this->assertStringNotContainsString('1122', $rawPayload2);
        $this->assertStringNotContainsString('3344', $rawPayload2);
        $this->assertStringContainsString('08099887766', $rawPayload2);
    }

    public function test_legacy_tainted_row_is_hidden_from_admin_ui_and_scrubbed_by_artisan_command(): void
    {
        // Insert a legacy tainted row directly via DB::table (bypassing Eloquent saving hook)
        $legacyId = DB::table('transaction_logs')->insertGetId([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'amount'                => '2500.00',
            'charges'               => '0.00',
            'amount_before'         => '50000.00',
            'amount_after'          => '47500.00',
            'status'                => 'successful',
            'category'              => 'airtime',
            'service_type'          => 'airtime',
            'provider'              => 'vtpass',
            'transaction_reference' => 'LEG-PIN-' . uniqid(),
            'payload'               => json_encode([
                'phone'           => '08055554444',
                'transaction_pin' => '6789',
                'cvv'             => '999',
            ]),
            'provider_response'     => json_encode([
                'status' => 'delivered',
                'pin'    => 'EXAM-PIN-7777',
            ]),
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);

        // 1. Admin wallet-transactions view MUST NOT expose transaction_pin or its value
        $response = $this->actingAs($this->admin, 'admin')
            ->get(route('wallet-transactions', $this->user->id))
            ->assertStatus(200);

        $html = $response->getContent();
        $this->assertStringNotContainsString('transaction_pin', $html);
        $this->assertStringNotContainsString('6789', $html);
        $this->assertStringContainsString('08055554444', $html);
        $this->assertStringContainsString('EXAM-PIN-7777', $html);

        // 2. Dry-run does not mutate DB
        $this->assertSame(0, Artisan::call('security:scrub-transaction-pins', ['--dry-run' => true]));
        $stillTainted = (string) DB::table('transaction_logs')->where('id', $legacyId)->value('payload');
        $this->assertStringContainsString('6789', $stillTainted);

        // 3. Real scrub permanently removes secrets from payload while keeping legitimate fields & provider_response
        $this->assertSame(0, Artisan::call('security:scrub-transaction-pins'));

        $scrubbedPayload = (string) DB::table('transaction_logs')->where('id', $legacyId)->value('payload');
        $intactProvider = (string) DB::table('transaction_logs')->where('id', $legacyId)->value('provider_response');

        $this->assertStringNotContainsString('transaction_pin', $scrubbedPayload);
        $this->assertStringNotContainsString('6789', $scrubbedPayload);
        $this->assertStringNotContainsString('999', $scrubbedPayload);
        $this->assertStringContainsString('08055554444', $scrubbedPayload);
        $this->assertStringContainsString('EXAM-PIN-7777', $intactProvider);
    }
}
