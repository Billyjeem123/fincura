<?php

namespace Tests\Feature\Safehaven;

use App\Models\SafeHavenIdentityVerification;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Notifications\SafeHavenVirtualAccountProvisionedNotification;
use App\Services\SafeHavenApiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class SafeHavenIdentityCreditCheckWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private string $testLogPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testLogPath = storage_path('logs/payment_webhook_test_' . Str::random(8) . '.log');
        config([
            'app.name'                             => 'BilpayTest',
            'services.safehaven_api.base_url'      => 'https://api.sandbox.safehavenmfb.com',
            'services.safehaven_api.client_id'     => '69ef1cfa18b622002415839c',
            'services.safehaven_api.default_account' => '0112427775',
            'services.safehaven_api.webhook_secret' => 'your_secret_token_here',
            'services.safehaven_api.webhook_ips'   => [],
            'logging.channels.payment'             => [
                'driver' => 'single',
                'path'   => $this->testLogPath,
                'level'  => 'debug',
            ],
        ]);

        Cache::put('safe_haven_access_token', [
            'access_token' => 'test-access-token',
            'expires_at'   => now()->addHour(),
        ], now()->addHour());
    }

    protected function tearDown(): void
    {
        if (file_exists($this->testLogPath)) {
            @unlink($this->testLogPath);
        }

        parent::tearDown();
    }

    private function createTestUser(string $suffix = ''): User
    {
        $uniq = $suffix ?: Str::lower(Str::random(6));
        $user = User::create([
            'first_name'    => 'Ada',
            'last_name'     => 'Okafor',
            'username'      => 'ada_' . $uniq,
            'email'         => "ada.{$uniq}@example.test",
            'phone'         => '08012345678',
            'password'      => Hash::make('Secret123!'),
            'pin'           => Hash::make('1234'),
            'role'          => 'user',
            'kyc_status'    => 'pending',
            'kyc_type'      => 'none',
            'account_level' => 'tier_0',
            'is_active'     => 1,
        ]);

        Wallet::create([
            'user_id' => $user->id,
            'amount'  => 0,
            'status'  => 'active',
        ]);

        return $user;
    }

    private function suppliedIdentityPayload(array $overrides = []): array
    {
        $payload = [
            'type'  => 'identityCreditCheck',
            'data'  => [
                '_id'               => '6ad6a425eff9ca9da02ec100',
                'clientId'          => '69ef1cfa18b622002415839c',
                'identityNumber'    => '22694092990',
                'type'              => 'BVN',
                'amount'            => 50,
                'status'            => 'SUCCESS',
                'debitAccountNumber'=> '0112427775',
                'vat'               => 0,
                'stampDuty'         => 0,
                'isDeleted'         => false,
                'otpVerified'       => true,
                'otpResendCount'    => 0,
                'createdAt'         => '2026-10-19T23:13:41.959Z',
                'updatedAt'         => '2026-12-04T05:21:03.125Z',
                '__v'               => 0,
                'debitMessage'      => 'Approved or completed successfully',
                'debitResponsCode'  => 200,
                'debitSessionId'    => '090286261019231342259958481029',
                'otpId'             => '6b124dbe4128190027e7364f',
                'creditResponsCode' => 200,
                'creditSessionId'   => '090286261019231410468772141511',
                'creditMessage'     => 'Approved or completed successfully',
            ],
            'token' => 'your_secret_token_here',
        ];

        if (isset($overrides['data'])) {
            $payload['data'] = array_merge($payload['data'], $overrides['data']);
            unset($overrides['data']);
        }

        return array_merge($payload, $overrides);
    }

    public function test_rejects_invalid_or_missing_webhook_token(): void
    {
        Notification::fake();

        $badPayload = $this->suppliedIdentityPayload(['token' => 'wrong_secret']);
        $this->postJson('/api/webhook/safehaven', $badPayload)->assertStatus(401);

        $missingTokenPayload = $this->suppliedIdentityPayload();
        unset($missingTokenPayload['token']);
        $this->postJson('/api/webhook/safehaven', $missingTokenPayload)->assertStatus(401);

        // Also enforce IP allowlist when configured
        config(['services.safehaven_api.webhook_ips' => ['10.20.30.40']]);
        $this->postJson('/api/webhook/safehaven', $this->suppliedIdentityPayload())->assertStatus(401);
        config(['services.safehaven_api.webhook_ips' => []]);

        // Route token & query token auth still enforce exact secret match
        $this->postJson('/api/webhook/safehaven/wrong_route_token', $missingTokenPayload)->assertStatus(401);

        $this->assertDatabaseCount('safehaven_identity_verifications', 0);
        Notification::assertNothingSent();
    }

    public function test_route_token_and_existing_transfer_validation_remain_intact(): void
    {
        Notification::fake();

        // Missing amount on a transfer event must still return 400 Invalid payload
        $invalidTransfer = [
            'type' => 'transfer',
            'data' => [
                '_id'    => '6ad6a425eff9ca9da02ec555',
                'type'   => 'Inwards',
                'status' => 'Completed',
            ],
        ];
        $this->postJson('/api/webhook/safehaven/your_secret_token_here', $invalidTransfer)->assertStatus(400);

        // Route-parameter token works identically for identityCreditCheck
        $unmatchedWithoutBodyToken = $this->suppliedIdentityPayload([
            'data' => ['_id' => '6ad6a425eff9ca9da02ec777'],
        ]);
        unset($unmatchedWithoutBodyToken['token']);

        $this->postJson('/api/webhook/safehaven/your_secret_token_here', $unmatchedWithoutBodyToken)->assertStatus(200);
        $this->assertDatabaseHas('payment_webhook_events', [
            'provider'   => 'safehaven',
            'event_type' => 'identityCreditCheck',
            'status'     => 'needs_review',
        ]);
    }

    public function test_successful_verification_provisions_virtual_account_sends_email_and_masks_sensitive_data(): void
    {
        Notification::fake();

        $user = $this->createTestUser('prov1');
        Settings::set('should_sweep', '0');

        Http::fake([
            'https://api.sandbox.safehavenmfb.com/identity/v2' => Http::response([
                'statusCode' => 200,
                'data'       => [
                    '_id'            => '6ad6a425eff9ca9da02ec100',
                    'identityNumber' => '22694092990',
                    'status'         => 'PENDING',
                ],
            ], 200),
            'https://api.sandbox.safehavenmfb.com/accounts/v2/subaccount' => Http::response([
                'statusCode' => 200,
                'message'    => 'Subaccount created',
                'data'       => [
                    '_id'               => '6ad6a425eff9ca9da02ec999',
                    'accountNumber'     => '8099887766',
                    'accountName'       => 'Ada Okafor',
                    'currencyCode'      => 'NGN',
                    'status'            => 'Active',
                    'externalReference' => 'SUBACC-20261207-0001',
                    'bvn'               => '22694092990',
                    'subAccountDetails' => [
                        'firstName' => 'Ada',
                        'lastName'  => 'Okafor',
                    ],
                ],
            ], 200),
        ]);

        // Step 1: Original verification request creates correlation record
        app(SafeHavenApiService::class)->initiateAccountCreation([
            'verification_type'   => 'BVN',
            'verification_number' => '22694092990',
        ], $user);

        $this->assertDatabaseHas('safehaven_identity_verifications', [
            'user_id'     => $user->id,
            'identity_id' => '6ad6a425eff9ca9da02ec100',
            'status'      => 'initiated',
        ]);

        $txCountBefore = TransactionLog::where('user_id', $user->id)->count();

        // Step 2: Deliver SafeHaven identityCreditCheck webhook (with body token)
        $response = $this->postJson('/api/webhook/safehaven', $this->suppliedIdentityPayload());
        $response->assertStatus(200);

        // Step 3: Assert VirtualAccount persisted, no wallet credit/tx created, inbox processed
        $va = VirtualAccount::where('user_id', $user->id)->where('provider', 'safehaven')->first();
        $this->assertNotNull($va);
        $this->assertSame('8099887766', $va->account_number);
        $this->assertNotNull($va->account_ready_email_sent_at);

        $this->assertSame($txCountBefore, TransactionLog::where('user_id', $user->id)->count());
        $this->assertEquals(0, (float) $user->wallet()->first()->amount);

        $this->assertDatabaseHas('payment_webhook_events', [
            'provider'   => 'safehaven',
            'event_type' => 'identityCreditCheck',
            'status'     => 'processed',
            'result'     => 'processed_account_provisioned',
        ]);

        $this->assertDatabaseHas('safehaven_identity_verifications', [
            'user_id'     => $user->id,
            'identity_id' => '6ad6a425eff9ca9da02ec100',
            'status'      => 'provisioned',
        ]);

        // Step 4: Assert email sent with provisioned account details
        Notification::assertSentToTimes($user, SafeHavenVirtualAccountProvisionedNotification::class, 1);
        Notification::assertSentTo($user, SafeHavenVirtualAccountProvisionedNotification::class, function ($notification) use ($user) {
            $rendered = $notification->toMail($user)->render();
            return str_contains($rendered, '8099887766') && str_contains($rendered, 'Safe Haven MFB');
        });

        // Step 5: Ensure BVN and webhook token are NOT exposed in logs or webhook inbox payload
        $storedEvent = DB::table('payment_webhook_events')
            ->where('provider', 'safehaven')
            ->where('event_type', 'identityCreditCheck')
            ->latest('id')
            ->first();
        $this->assertNotNull($storedEvent);
        $this->assertStringNotContainsString('22694092990', (string) $storedEvent->payload);
        $this->assertStringNotContainsString('your_secret_token_here', (string) $storedEvent->payload);

        $logContents = file_exists($this->testLogPath) ? file_get_contents($this->testLogPath) : '';
        $this->assertStringNotContainsString('22694092990', (string) $logContents);
        $this->assertStringNotContainsString('your_secret_token_here', (string) $logContents);
    }

    public function test_already_provisioned_account_skips_duplicate_creation_and_sends_email_only_once_across_duplicates(): void
    {
        Notification::fake();

        $user = $this->createTestUser('existing1');

        SafeHavenIdentityVerification::create([
            'user_id'              => $user->id,
            'identity_id'          => '6ad6a425eff9ca9da02ec200',
            'identity_type'        => 'BVN',
            'identity_number_hash' => SafeHavenApiService::hashIdentityNumber('22694092990'),
            'status'               => 'otp_validated',
            'otp_verified'         => true,
        ]);

        $existingVa = VirtualAccount::create([
            'user_id'        => $user->id,
            'wallet_id'      => $user->wallet->id,
            'account_number' => '8011223344',
            'account_name'   => 'Ada Okafor',
            'bank_name'      => 'Safe Haven MFB',
            'provider'       => 'safehaven',
        ]);

        Http::fake(); // Fail if any outbound SafeHaven subaccount creation call is made

        $payload = $this->suppliedIdentityPayload([
            'data' => ['_id' => '6ad6a425eff9ca9da02ec200'],
        ]);

        // First webhook confirms existing VA and sends email once
        $this->postJson('/api/webhook/safehaven', $payload)->assertStatus(200);
        Http::assertNothingSent();
        Notification::assertSentToTimes($user, SafeHavenVirtualAccountProvisionedNotification::class, 1);

        // Exact duplicate delivery must not send another email or transaction
        $this->postJson('/api/webhook/safehaven', $payload)->assertStatus(200);
        // Even a distinct status casing ('Completed') for the same user must NOT duplicate email
        $variantPayload = $this->suppliedIdentityPayload([
            'data' => ['_id' => '6ad6a425eff9ca9da02ec200', 'status' => 'Completed'],
        ]);
        $this->postJson('/api/webhook/safehaven', $variantPayload)->assertStatus(200);

        Http::assertNothingSent();
        Notification::assertSentToTimes($user, SafeHavenVirtualAccountProvisionedNotification::class, 1);
        $this->assertSame(1, VirtualAccount::where('user_id', $user->id)->where('provider', 'safehaven')->count());
        $this->assertSame(0, TransactionLog::where('user_id', $user->id)->count());
        $this->assertNotNull($existingVa->fresh()->account_ready_email_sent_at);
    }

    public function test_account_creation_failure_does_not_send_email_and_marks_inbox_failed_for_retry(): void
    {
        Notification::fake();

        $user = $this->createTestUser('fail1');
        SafeHavenIdentityVerification::create([
            'user_id'              => $user->id,
            'identity_id'          => '6ad6a425eff9ca9da02ec300',
            'identity_type'        => 'BVN',
            'identity_number_hash' => SafeHavenApiService::hashIdentityNumber('22694092990'),
            'external_reference'   => 'SUBACC-FAIL-001',
            'email_address'        => $user->email,
            'phone_number'         => '2348012345678',
            'status'               => 'initiated',
        ]);

        Http::fake([
            'https://api.sandbox.safehavenmfb.com/accounts/v2/subaccount' => Http::response([
                'statusCode' => 500,
                'message'    => 'Upstream failure',
            ], 500),
        ]);

        $payload = $this->suppliedIdentityPayload([
            'data' => ['_id' => '6ad6a425eff9ca9da02ec300'],
        ]);

        $this->postJson('/api/webhook/safehaven', $payload)->assertStatus(200);

        $this->assertDatabaseMissing('virtual_accounts', [
            'user_id'  => $user->id,
            'provider' => 'safehaven',
        ]);

        $this->assertDatabaseHas('payment_webhook_events', [
            'provider'   => 'safehaven',
            'event_type' => 'identityCreditCheck',
            'status'     => 'failed',
        ]);

        Notification::assertNothingSent();
    }

    public function test_pending_unsuccessful_malformed_and_unmatched_events_are_handled_safely(): void
    {
        Notification::fake();
        Http::fake();

        $user = $this->createTestUser('states1');
        SafeHavenIdentityVerification::create([
            'user_id'            => $user->id,
            'identity_id'        => '6ad6a425eff9ca9da02ec400',
            'identity_type'      => 'BVN',
            'external_reference' => 'SUBACC-STATE-001',
            'email_address'      => $user->email,
            'phone_number'       => '2348012345678',
            'status'             => 'initiated',
        ]);

        // 1. Pending status -> no VA, no email
        $pendingPayload = $this->suppliedIdentityPayload([
            'data' => ['_id' => '6ad6a425eff9ca9da02ec400', 'status' => 'PENDING', 'otpVerified' => false],
        ]);
        $this->postJson('/api/webhook/safehaven', $pendingPayload)->assertStatus(200);
        $this->assertDatabaseHas('safehaven_identity_verifications', [
            'identity_id' => '6ad6a425eff9ca9da02ec400',
            'status'      => 'awaiting_otp',
        ]);

        // 2. Failed status -> marked failed, no VA, no email
        $failedPayload = $this->suppliedIdentityPayload([
            'data' => ['_id' => '6ad6a425eff9ca9da02ec400', 'status' => 'FAILED'],
        ]);
        $this->postJson('/api/webhook/safehaven', $failedPayload)->assertStatus(200);
        $this->assertDatabaseHas('safehaven_identity_verifications', [
            'identity_id' => '6ad6a425eff9ca9da02ec400',
            'status'      => 'failed',
        ]);

        // 3. Malformed payload (missing status) -> HTTP 400
        $malformedPayload = $this->suppliedIdentityPayload();
        unset($malformedPayload['data']['status']);
        $this->postJson('/api/webhook/safehaven', $malformedPayload)->assertStatus(400);

        // 4. Unmatched customer -> stored as needs_review, no VA, no email
        $unmatchedPayload = $this->suppliedIdentityPayload([
            'data' => ['_id' => '6ad6a425eff9ca9da02ec999_unmatched', 'identityNumber' => '99999999999'],
        ]);
        $this->postJson('/api/webhook/safehaven', $unmatchedPayload)->assertStatus(200);
        $this->assertDatabaseHas('payment_webhook_events', [
            'provider'   => 'safehaven',
            'event_type' => 'identityCreditCheck',
            'status'     => 'needs_review',
        ]);

        Http::assertNothingSent();
        Notification::assertNothingSent();
        $this->assertDatabaseMissing('virtual_accounts', [
            'user_id'  => $user->id,
            'provider' => 'safehaven',
        ]);
    }
}
