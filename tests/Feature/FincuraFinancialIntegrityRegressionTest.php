<?php

namespace Tests\Feature;

use App\Events\PushNotificationEvent;
use App\Http\Controllers\v1\Admin\AdminWalletTransactionController;
use App\Http\Controllers\v1\Admin\NetworkProviderController;
use App\Http\Controllers\v1\Betting\NCWalletController;
use App\Http\Requests\AdminWalletRequest;
use App\Http\Requests\SubmitAirtimeRequest;
use App\Models\Admin;
use App\Models\AirtimeToCash;
use App\Models\GiftCard;
use App\Models\KoraPayTransaction;
use App\Models\NetworkProvider;
use App\Models\PaymentServiceCharges;
use App\Models\PlatformRevenue;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Services\GiftCardService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class FincuraFinancialIntegrityRegressionTest extends TestCase
{
    protected User $user;
    protected Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        // Isolated in-memory SQLite connection so tests NEVER touch any live/local MySQL database
        Config::set('database.connections.fincura_sqlite_test', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
        Config::set('database.default', 'fincura_sqlite_test');
        DB::purge('fincura_sqlite_test');
        DB::reconnect('fincura_sqlite_test');

        $this->buildInMemorySchema();

        Event::fake([PushNotificationEvent::class]);
        Notification::fake();

        $this->user = User::forceCreate([
            'first_name'    => 'Ada',
            'last_name'     => 'Lovelace',
            'email'         => 'ada@fincura.test',
            'phone'         => '08011112222',
            'password'      => Hash::make('Secret123!'),
            'pin'           => Hash::make('1234'),
            'account_level' => 'tier_2',
            'is_active'     => true,
        ]);

        $this->wallet = Wallet::forceCreate([
            'user_id'       => $this->user->id,
            'amount'        => '1000.00',
            'locked_amount' => '0.00',
            'status'        => 'active',
        ]);
    }

    private function buildInMemorySchema(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->unique();
            $t->string('phone')->nullable();
            $t->string('password')->nullable();
            $t->string('pin')->nullable();
            $t->string('otp')->nullable();
            $t->string('account_level')->default('tier_1');
            $t->boolean('is_active')->default(true);
            $t->boolean('is_account_restricted')->default(false);
            $t->boolean('is_ban')->default(false);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('admins', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password')->nullable();
            $t->string('role')->default('super-admin');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('wallets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->decimal('amount', 15, 2)->default(0);
            $t->decimal('locked_amount', 15, 2)->default(0);
            $t->string('status')->default('active');
            $t->boolean('has_exceeded_limit')->default(false);
            $t->timestamps();
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->text('value')->nullable();
            $t->timestamps();
        });

        Schema::create('tiers', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->decimal('daily_limit', 15, 2)->nullable();
            $t->decimal('wallet_balance', 15, 2)->nullable();
            $t->timestamps();
        });

        Schema::create('user_devices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('device_id')->nullable();
            $t->boolean('is_restricted')->default(false);
            $t->timestamp('restriction_lifts_at')->nullable();
            $t->timestamps();
        });

        Schema::create('transaction_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('wallet_id')->nullable();
            $t->string('type')->nullable();
            $t->string('category')->nullable();
            $t->string('service_type')->nullable();
            $t->string('purpose')->nullable();
            $t->string('payable_type')->nullable();
            $t->unsignedBigInteger('payable_id')->nullable();
            $t->decimal('amount', 15, 2)->default(0);
            $t->decimal('charges', 15, 2)->default(0);
            $t->decimal('fee', 15, 2)->default(0);
            $t->decimal('amount_before', 15, 2)->default(0);
            $t->decimal('amount_after', 15, 2)->default(0);
            $t->string('currency')->default('NGN');
            $t->string('status')->default('pending');
            $t->string('fee_sweep_status')->nullable();
            $t->string('provider')->nullable();
            $t->string('channel')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('transaction_reference')->nullable();
            $t->string('image')->nullable();
            $t->string('description')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->text('provider_response')->nullable();
            $t->text('payload')->nullable();
            $t->timestamps();
        });

        Schema::create('admin_activity_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('activity');
            $t->text('description')->nullable();
            $t->text('page_url')->nullable();
            $t->text('properties')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->timestamps();
        });

        Schema::create('virtual_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('account_name')->nullable();
            $t->string('bank_name')->nullable();
            $t->string('bank_code')->nullable();
            $t->string('account_number')->nullable();
            $t->string('account_reference')->nullable();
            $t->string('provider')->default('safehaven');
            $t->string('status')->default('active');
            $t->timestamps();
        });

        Schema::create('user_activity_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('activity')->nullable();
            $t->text('description')->nullable();
            $t->text('page_url')->nullable();
            $t->string('ip_address')->nullable();
            $t->string('user_agent')->nullable();
            $t->text('properties')->nullable();
            $t->timestamps();
        });

        Schema::create('network_providers', function (Blueprint $t) {
            $t->id();
            $t->string('network_name');
            $t->decimal('admin_rate', 5, 2)->default(10.00);
            $t->string('transfer_number')->nullable();
            $t->boolean('is_active')->default(true);
            $t->string('description')->nullable();
            $t->timestamps();
        });

        Schema::create('airtime_to_cash', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('network_provider_id');
            $t->string('network_provider')->nullable();
            $t->decimal('amount', 15, 2);
            $t->string('file')->nullable();
            $t->text('message')->nullable();
            $t->string('status')->default('pending');
            $t->boolean('is_completed')->default(false);
            $t->timestamps();
        });

        Schema::create('gift_cards', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('type_id')->nullable();
            $t->string('country')->nullable();
            $t->decimal('value', 15, 2)->default(0);
            $t->decimal('evaluated_value', 15, 2)->default(0);
            $t->string('code')->nullable();
            $t->string('image_path')->nullable();
            $t->string('currency')->default('USD');
            $t->string('status')->default('pending');
            $t->timestamps();
        });

        Schema::create('payment_service_charges', function (Blueprint $t) {
            $t->id();
            $t->string('services');
            $t->decimal('amount', 15, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('platform_revenues', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('transaction_id')->nullable();
            $t->string('product_name')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->decimal('amount', 15, 2)->default(0);
            $t->decimal('commission', 15, 2)->default(0);
            $t->decimal('profit', 15, 2)->default(0);
            $t->string('platform')->nullable();
            $t->decimal('platform_charges', 15, 2)->default(0);
            $t->string('unique_element')->nullable();
            $t->string('channel')->nullable();
            $t->string('response_code')->nullable();
            $t->timestamp('transaction_date')->nullable();
            $t->text('raw_response')->nullable();
            $t->timestamps();
        });

        Schema::create('korapay_transactions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('reference')->unique();
            $t->string('provider_reference')->nullable();
            $t->string('type', 32);
            $t->string('status', 32)->default('processing');
            $t->decimal('amount', 15, 2);
            $t->decimal('fee', 15, 2)->default(0);
            $t->string('currency', 10)->default('NGN');
            $t->string('account_number', 32)->nullable();
            $t->string('account_name')->nullable();
            $t->string('bank_code', 20)->nullable();
            $t->string('narration')->nullable();
            $t->text('metadata')->nullable();
            $t->timestamps();
        });
    }

    public function test_airtime_to_cash_verifies_pin_before_create_does_not_credit_immediately_and_prevents_double_approval(): void
    {
        $mtn = NetworkProvider::create([
            'network_name'    => 'MTN',
            'admin_rate'      => '15.00', // 15% fee -> 85% payout
            'transfer_number' => '08030000000',
            'is_active'       => true,
        ]);

        Auth::login($this->user);
        $controller = app(NetworkProviderController::class);

        // 1. Wrong PIN must return 403 and NOT create any AirtimeToCash row
        $badPinReq = new class(['network_provider_id' => $mtn->id, 'amount' => 1000, 'file' => 'proof.png', 'transaction_pin' => '9999']) extends SubmitAirtimeRequest {
            public function __construct(private array $payload) { parent::__construct(); }
            public function validated($key = null, $default = null) { return $this->payload; }
        };
        $badPinResp = $controller->submitRequest($badPinReq);
        $this->assertSame(403, $badPinResp->getStatusCode());
        $this->assertSame(0, AirtimeToCash::count());
        $this->assertSame('1000.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        // 2. Valid PIN creates pending request WITHOUT crediting wallet immediately
        $validReq = new class(['network_provider_id' => $mtn->id, 'amount' => 1000, 'file' => 'proof.png', 'transaction_pin' => '1234']) extends SubmitAirtimeRequest {
            public function __construct(private array $payload) { parent::__construct(); }
            public function validated($key = null, $default = null) { return $this->payload; }
        };
        $submitResp = $controller->submitRequest($validReq);
        $this->assertSame(201, $submitResp->getStatusCode());
        $this->assertSame(1, AirtimeToCash::count());
        $this->assertSame('pending', AirtimeToCash::first()->status);
        $this->assertSame('1000.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        // 3. Admin approves after reviewing proof -> credits 850.00 (1000 - 15%) and logs amount_before/amount_after
        $transfer = AirtimeToCash::first();
        $controller->approveTransfer($transfer->id);

        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertTrue($transfer->fresh()->is_completed);
        $this->assertSame('1850.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        $log = TransactionLog::where('category', 'airtime_to_cash')->firstOrFail();
        $this->assertSame('1000.00', number_format((float) $log->amount_before, 2, '.', ''));
        $this->assertSame('1850.00', number_format((float) $log->amount_after, 2, '.', ''));
        $this->assertSame('850.00', number_format((float) $log->amount, 2, '.', ''));

        // 4. Second approveTransfer (double-click) or rejectTransfer must NOT double-credit or flip status
        $controller->approveTransfer($transfer->id);
        $controller->rejectTransfer($transfer->id);

        $this->assertSame('1850.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));
        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertSame(1, TransactionLog::where('category', 'airtime_to_cash')->count());
    }

    public function test_giftcard_confirm_payment_locks_row_and_blocks_double_credit(): void
    {
        $giftCard = GiftCard::forceCreate([
            'user_id'         => $this->user->id,
            'country'         => 'US',
            'value'           => '50.00',
            'evaluated_value' => '12500.00',
            'currency'        => 'USD',
            'status'          => 'pending',
        ]);

        $service = app(GiftCardService::class);
        $service->confirmPayment($giftCard);

        $this->assertSame('paid', $giftCard->fresh()->status);
        $this->assertSame('13500.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        // Second approval attempt MUST throw RuntimeException and leave wallet at 13500.00
        try {
            $service->confirmPayment($giftCard->fresh());
            $this->fail('Expected RuntimeException on duplicate gift card approval.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('already been processed', $e->getMessage());
        }

        $this->assertSame('13500.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));
    }

    public function test_ncwallet_5xx_does_not_blind_refund_4xx_refunds_with_ledger_and_client_charge_is_ignored(): void
    {
        Config::set('services.ncwallet.base_url', 'https://ncwallet.test/api/v1');
        Config::set('services.ncwallet.secret_key', 'nc_sec');
        Config::set('services.ncwallet.pin', '0000');

        \App\Models\Settings::set('preferred_provider', 'nomba');
        \App\Models\Tier::forceCreate([
            'name'           => 'tier_2',
            'daily_limit'    => '500000.00',
            'wallet_balance' => '1000000.00',
        ]);
        \App\Models\VirtualAccount::forceCreate([
            'user_id'        => $this->user->id,
            'account_name'   => 'Ada Lovelace',
            'bank_name'      => 'Nomba MFB',
            'account_number' => '9900112233',
            'provider'       => 'nomba',
        ]);

        PaymentServiceCharges::create(['services' => 'betting', 'amount' => '50.00']);
        $this->wallet->update(['amount' => '5000.00']);
        Auth::login($this->user);

        Http::fake([
            'ncwallet.test/api/v1/betting' => Http::sequence()
                ->push(['message' => 'Gateway Timeout'], 504)
                ->push(['message' => 'Invalid customer'], 400)
                ->push(['status' => 'success', 'data' => ['customer_id' => 'BET123', 'status' => 'Successful']], 200),
        ]);

        $controller = app(NCWalletController::class);

        // 1. HTTP 504 timeout -> must return 202 processing and NOT auto-refund the debited 1050.00!
        $res504 = $controller->fundBettingAccount([
            'amount'          => 1000,
            'product'         => '1',
            'customer_id'     => 'BET123',
            'transaction_pin' => '1234',
        ]);
        $this->assertSame(202, $res504->getStatusCode());
        $this->assertSame('3950.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        // 2. HTTP 400 definitive rejection -> debits 1050.00 then atomically refunds 1050.00 back to 3950.00 with credit refund row!
        $res400 = $controller->fundBettingAccount([
            'amount'          => 1000,
            'product'         => '1',
            'customer_id'     => 'BAD_ID',
            'transaction_pin' => '1234',
        ]);
        $this->assertSame(400, $res400->getStatusCode());
        $this->assertSame('3950.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));
        $refundLog = TransactionLog::where('service_type', 'betting_refund')->firstOrFail();
        $this->assertSame('2900.00', number_format((float) $refundLog->amount_before, 2, '.', ''));
        $this->assertSame('3950.00', number_format((float) $refundLog->amount_after, 2, '.', ''));

        // 3. HTTP 200 success with attacker-supplied request()->merge(['charge' => 999999]) -> records server charge (50.00), NOT 999999!
        request()->merge(['charge' => 999999]);
        $res200 = $controller->fundBettingAccount([
            'amount'          => 1000,
            'product'         => '1',
            'customer_id'     => 'BET123',
            'transaction_pin' => '1234',
        ]);
        $this->assertSame(200, $res200->getStatusCode());
        $this->assertSame('2900.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        $rev = PlatformRevenue::where('platform', 'ncwallet')->firstOrFail();
        $this->assertSame('50.00', number_format((float) $rev->platform_charges, 2, '.', ''));
    }

    public function test_admin_wallet_funding_prevents_debit_underflow_and_records_exact_before_after_ledger(): void
    {
        $admin = Admin::forceCreate([
            'name'      => 'Super Admin',
            'email'     => 'admin@fincura.test',
            'password'  => Hash::make('Admin123!'),
            'role'      => 'super-admin',
            'is_active' => true,
        ]);
        Auth::guard('admin')->login($admin);

        $controller = app(AdminWalletTransactionController::class);

        // 1. Debit exceeding 1000.00 balance must fail safely without mutating wallet
        $overDebitReq = new class([
            'user_id'          => $this->user->id,
            'amount'           => '5000.00',
            'transaction_type' => 'debit',
            'funding_type'     => 'manual_adjustment',
            'description'      => 'Over-debit test',
        ]) extends AdminWalletRequest {
            public function __construct(private array $payload) { parent::__construct(); }
            public function validated($key = null, $default = null) { return $this->payload; }
        };
        $controller->fund($overDebitReq);
        $this->assertSame('1000.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));
        $this->assertSame(0, TransactionLog::where('provider', 'admin_manual')->count());

        // 2. Credit +2500.00 -> 1000.00 to 3500.00
        $creditReq = new class([
            'user_id'          => $this->user->id,
            'amount'           => '2500.00',
            'transaction_type' => 'credit',
            'funding_type'     => 'manual_adjustment',
            'description'      => 'Manual credit',
        ]) extends AdminWalletRequest {
            public function __construct(private array $payload) { parent::__construct(); }
            public function validated($key = null, $default = null) { return $this->payload; }
        };
        $controller->fund($creditReq);
        $this->assertSame('3500.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        // 3. Debit -500.00 -> 3500.00 to 3000.00
        $debitReq = new class([
            'user_id'          => $this->user->id,
            'amount'           => '500.00',
            'transaction_type' => 'debit',
            'funding_type'     => 'manual_adjustment',
            'description'      => 'Manual debit',
        ]) extends AdminWalletRequest {
            public function __construct(private array $payload) { parent::__construct(); }
            public function validated($key = null, $default = null) { return $this->payload; }
        };
        $controller->fund($debitReq);
        $this->assertSame('3000.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        $logs = TransactionLog::where('provider', 'admin_manual')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('1000.00', number_format((float) $logs[0]->amount_before, 2, '.', ''));
        $this->assertSame('3500.00', number_format((float) $logs[0]->amount_after, 2, '.', ''));
        $this->assertSame('3500.00', number_format((float) $logs[1]->amount_before, 2, '.', ''));
        $this->assertSame('3000.00', number_format((float) $logs[1]->amount_after, 2, '.', ''));
    }

    public function test_korapay_reconcile_payouts_command_refunds_failed_processing_payout_once_idempotently(): void
    {
        Config::set('services.korapay.base_url', 'https://api.korapay.com');
        Config::set('services.korapay.secret_key', 'sk_test_reconcile');

        $reference = 'FNC-KPY-STUCK-001';

        $koraTx = KoraPayTransaction::forceCreate([
            'user_id'        => $this->user->id,
            'reference'      => $reference,
            'type'           => 'payout',
            'status'         => 'processing',
            'amount'         => '2000.00',
            'fee'            => '0.00',
            'currency'       => 'NGN',
            'account_number' => '0123456789',
            'account_name'   => 'Grace Hopper',
            'bank_code'      => '033',
            'created_at'     => now()->subMinutes(10),
            'updated_at'     => now()->subMinutes(10),
        ]);

        TransactionLog::create([
            'user_id'               => $this->user->id,
            'wallet_id'             => $this->wallet->id,
            'type'                  => 'debit',
            'category'              => 'external_bank_transfer',
            'service_type'          => 'external_bank_transfer',
            'provider'              => 'korapay',
            'amount'                => '2000.00',
            'amount_before'         => '3000.00',
            'amount_after'          => '1000.00',
            'status'                => 'processing',
            'transaction_reference' => $reference,
            'currency'              => 'NGN',
        ]);

        Http::fake([
            "api.korapay.com/merchant/api/v1/transactions/{$reference}" => Http::response([
                'status'  => true,
                'message' => 'Transaction retrieved successfully',
                'data'    => [
                    'reference' => $reference,
                    'status'    => 'failed',
                    'amount'    => 2000,
                    'currency'  => 'NGN',
                ],
            ], 200),
        ]);

        // Run 1 -> reconciles failed payout, refunds 2000.00 (1000 -> 3000), logs payout_refund:<ref>
        Artisan::call('korapay:reconcile-payouts');

        $this->assertSame('failed', $koraTx->fresh()->status);
        $this->assertSame('3000.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));

        $refundLog = TransactionLog::where('transaction_reference', 'payout_refund:' . $reference)->firstOrFail();
        $this->assertSame('1000.00', number_format((float) $refundLog->amount_before, 2, '.', ''));
        $this->assertSame('3000.00', number_format((float) $refundLog->amount_after, 2, '.', ''));

        // Run 2 -> idempotent no-op, balance stays 3000.00
        Artisan::call('korapay:reconcile-payouts');
        $this->assertSame('3000.00', number_format((float) $this->wallet->fresh()->amount, 2, '.', ''));
        $this->assertSame(1, TransactionLog::where('transaction_reference', 'payout_refund:' . $reference)->count());
    }

    public function test_provider_management_update_persists_setting_and_writes_admin_activity_log(): void
    {
        $admin = Admin::forceCreate([
            'name'      => 'Ops Admin',
            'email'     => 'ops@fincura.test',
            'password'  => Hash::make('Admin123!'),
            'role'      => 'super-admin',
            'is_active' => true,
        ]);
        Auth::guard('admin')->login($admin);

        $controller = app(\App\Http\Controllers\v1\Admin\ProviderManagementController::class);
        $req = \Illuminate\Http\Request::create('/admin/providers/update', 'POST', [
            'domain'                => 'payment',
            'provider'              => 'korapay',
            'korapay_vba_bank_code' => '035',
        ], [], [], ['HTTP_ACCEPT' => 'application/json']);

        $resp = $controller->update($req);
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertSame('korapay', \App\Models\Settings::get('preferred_provider'));
        $this->assertSame('035', \App\Models\Settings::get('korapay_vba_bank_code'));

        $audit = \App\Models\AdminActivityLog::where('activity', 'provider_switched')->firstOrFail();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertStringContainsString('korapay', $audit->description);

        // Non-allowlisted provider (e.g. removed paystack) MUST be rejected with 422
        $badReq = \Illuminate\Http\Request::create('/admin/providers/update', 'POST', [
            'domain'   => 'payment',
            'provider' => 'paystack',
        ], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $badResp = $controller->update($badReq);
        $this->assertSame(422, $badResp->getStatusCode());
        $this->assertSame('korapay', \App\Models\Settings::get('preferred_provider'));
    }
}
