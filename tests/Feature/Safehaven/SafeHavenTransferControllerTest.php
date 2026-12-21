<?php

namespace Tests\Feature\Safehaven;

use App\Http\Controllers\v1\Payment\SafeHavenTransferController;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Services\SafeHavenApiService;
use App\Services\SafeHavenRevenueSweepService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;


class SafeHavenTransferControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;
    protected Wallet $wallet;
    protected $fraudServiceMock;
    protected $apiServiceMock;
    protected $sweepServiceMock;
    protected SafeHavenTransferController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Fetch or create the user matching billy@gmil.com with required NOT NULL columns
        $this->user = User::firstOrCreate(
            ['email' => 'billy@gmil.com'],
            [
                'first_name' => 'Billy',
                'last_name'  => 'Doe',
                'username'   => 'billy_doe',
                'phone'      => '08012345678',
                'pin'        => Hash::make('1234'),
                'role'       => 'user',
                'kyc_status' => 'pending',
                'kyc_type'   => 'none',
                'is_active'  => 1,
                'account_level' => 'tier_2'
            ]
        );

        // Ensure PIN is always set to hashed '1234' for clean test state
        $this->user->update([
            'pin' => Hash::make('1234')
        ]);

        // 2. Fetch existing wallet or create one with 10,000 NGN
        $this->wallet = Wallet::firstOrCreate(
            ['user_id' => $this->user->id],
            ['amount'  => 1000000.00]
        );

        // Reset balance to 10,000 for strict test isolation
        $this->wallet->update(['amount' => 10000.00]);

        // 3. Create or fetch virtual account (matching NOT NULL columns: bank_name, account_number)
        $this->user->virtual_accounts()->firstOrCreate(
            ['account_number' => '9900112233'],
            [
                'wallet_id'    => $this->wallet->id,
                'bank_name'    => 'SafeHaven Microfinance Bank',
                'account_name' => 'Billy Doe',
                'provider'     => 'safehaven',
            ]
        );

        Auth::login($this->user);

        // 4. Mock Services
        $this->apiServiceMock = Mockery::mock(SafeHavenApiService::class);
        $this->sweepServiceMock = Mockery::mock(SafeHavenRevenueSweepService::class);

        $this->fraudServiceMock = Mockery::mock(\App\Services\FraudDetectionService::class);
        $this->apiServiceMock   = Mockery::mock(SafeHavenApiService::class);
        $this->sweepServiceMock = Mockery::mock(SafeHavenRevenueSweepService::class);

        // Standard default mock behaviors
        $this->fraudServiceMock->shouldReceive('check')->byDefault()->andReturn(true); // Add default mock methods if needed
        $this->apiServiceMock->shouldReceive('resolveDebitAccount')->byDefault()->andReturn('1234567890');

        // Standard default mock behavior
        $this->apiServiceMock->shouldReceive('resolveDebitAccount')->byDefault()->andReturn('1234567890');

        $this->controller = new SafeHavenTransferController(
            $this->fraudServiceMock,
            $this->apiServiceMock,
            $this->sweepServiceMock
        );
    }
    private function getPayload(array $overrides = []): array
    {
        return array_merge([
            'amount' => 2000,
            'account_number' => '0123456789',
            'account_name' => 'Jane Doe',
            'bank_code' => '058',
            'transaction_pin' => '1234',
            'narration' => 'Test transfer'
        ], $overrides);
    }

    /** @test */
    public function it_successfully_executes_a_transfer_when_all_conditions_are_met()
    {
        $payload = $this->getPayload();

        // Mock Name Enquiry
        $this->apiServiceMock->shouldReceive('nameEnquiry')
            ->once()
            ->with($payload['account_number'], $payload['bank_code'])
            ->andReturn([
                'data' => [
                    'sessionId' => 'SESS_123456',
                    'accountName' => 'Jane Doe'
                ]
            ]);

        // Mock Transfer Execution
        $this->apiServiceMock->shouldReceive('executeTransfer')
            ->once()
            ->andReturn([
                'statusCode' => 200,
                'data' => [
                    'sessionId' => 'SESS_123456',
                    'status' => 'COMPLETED',
                    'transactionReference' => 'SH_REF_999'
                ]
            ]);

        $result = $this->controller->processTransfer($payload);

        $this->assertTrue($result['success']);
        $this->assertEquals('Transfer completed successfully', $result['message']);

        // Assert Wallet Debited (2000 transferred + 0 fee = 2000)
        $this->assertDatabaseHas('wallets', [
            'id' => $this->wallet->id,
            'amount' => 8000.00
        ]);

        // Assert Transaction Log created with status success
        $this->assertDatabaseHas('transaction_logs', [
            'user_id' => $this->user->id,
            'amount' => 2000,
            'status' => 'success'
        ]);
    }

    /** @test */
    public function it_fails_when_transaction_pin_is_invalid()
    {
        $payload = $this->getPayload(['transaction_pin' => '9999']);

        $result = $this->controller->processTransfer($payload);

        $this->assertFalse($result['success']);
        $this->assertEquals('Invalid transaction PIN', $result['message']);

        // Assert Wallet Balance Unchanged
        $this->assertEquals(10000.00, $this->wallet->fresh()->amount);
    }

    /** @test */
    public function it_fails_due_to_insufficient_wallet_balance()
    {
        $payload = $this->getPayload(['amount' => 50000]); // Balance is only 10,000

        $this->apiServiceMock->shouldReceive('nameEnquiry')->andReturn([
            'data' => ['sessionId' => 'SESS_123']
        ]);

        $result = $this->controller->processTransfer($payload);

        $this->assertFalse($result['success']);
        $this->assertEquals('Insufficient wallet balance', $result['message']);

        // Assert No DB Changes
        $this->assertEquals(10000.00, $this->wallet->fresh()->amount);
        $this->assertDatabaseCount('transaction_logs', 0);
    }

    /** @test */
    public function it_instantly_refunds_wallet_when_provider_returns_400_rejection()
    {
        $payload = $this->getPayload();

        $this->apiServiceMock->shouldReceive('nameEnquiry')->andReturn([
            'data' => ['sessionId' => 'SESS_123']
        ]);

        // Mock 400 rejection from SafeHaven
        $this->apiServiceMock->shouldReceive('executeTransfer')->andReturn([
            'statusCode' => 400,
            'message' => 'Account blocked by receiving bank'
        ]);

        $result = $this->controller->processTransfer($payload);

        $this->assertFalse($result['success']);
        $this->assertEquals('Account blocked by receiving bank', $result['message']);

        // Assert atomic pre-debit was reversed (Balance returned to 10000)
        $this->assertEquals(10000.00, $this->wallet->fresh()->amount);

        // Assert Transaction Log marked as failed
        $this->assertDatabaseHas('transaction_logs', [
            'user_id' => $this->user->id,
            'status' => 'failed'
        ]);
    }

    /** @test */
    public function it_marks_transaction_as_processing_and_does_not_refund_on_500_provider_error()
    {
        $payload = $this->getPayload();

        $this->apiServiceMock->shouldReceive('nameEnquiry')->andReturn([
            'data' => ['sessionId' => 'SESS_123']
        ]);

        // Mock 500 internal server error or network timeout from SafeHaven
        $this->apiServiceMock->shouldReceive('executeTransfer')->andReturn([
            'statusCode' => 500,
            'message' => 'Provider timeout or upstream gateway error'
        ]);

        $result = $this->controller->processTransfer($payload);

        $this->assertTrue($result['success']);
        $this->assertEquals('Transfer is processing. We will confirm the final status shortly.', $result['message']);

        // Assert balance stays debited (10000 - 2000 = 8000) for safety until reconciliation
        $this->assertEquals(8000.00, $this->wallet->fresh()->amount);

        // Assert Transaction status is set to 'processing'
        $this->assertDatabaseHas('transaction_logs', [
            'user_id' => $this->user->id,
            'status' => 'processing'
        ]);
    }

    /** @test */
    public function it_prevents_double_spending_race_conditions_with_wallet_locks()
    {
        // Set user wallet balance to exactly 2000
        $this->wallet->update(['amount' => 2000.00]);

        $payload = $this->getPayload(['amount' => 2000.00]);

        $this->apiServiceMock->shouldReceive('nameEnquiry')->andReturn([
            'data' => ['sessionId' => 'SESS_RACE_1']
        ]);

        $this->apiServiceMock->shouldReceive('executeTransfer')->andReturn([
            'statusCode' => 200,
            'data' => ['status' => 'COMPLETED']
        ]);

        // Simulate concurrent requests trying to debit 2000 twice
        $firstRequestResult = null;
        $secondRequestResult = null;

        DB::transaction(function () use ($payload, &$firstRequestResult, &$secondRequestResult) {
            // Request 1 succeeds
            $firstRequestResult = $this->controller->processTransfer($payload);

            // Request 2 fails because balance is now 0
            $secondRequestResult = $this->controller->processTransfer($payload);
        });

        $this->assertTrue($firstRequestResult['success']);
        $this->assertFalse($secondRequestResult['success']);
        $this->assertEquals('Insufficient wallet balance', $secondRequestResult['message']);

        // Wallet balance must never drop below zero
        $this->assertEquals(0.00, $this->wallet->fresh()->amount);
    }

    /** @test */
    public function it_intercepts_duplicate_requests_using_idempotency_key()
    {
        $idempotencyKey = 'IDEM_KEY_UNIQUE_999';

        // Pre-create an existing transaction log with this idempotency key
        TransactionLog::create([
            'user_id' => $this->user->id,
            'wallet_id' => $this->wallet->id,
            'type' => 'debit',
            'amount' => 2000,
            'status' => 'successful',
            'idempotency_key' => $idempotencyKey,
            'transaction_reference' => 'TX_EXISTING_123',
            'category' => 'external_bank_transfer',
            'service_type' => 'external_bank_transfer',
        ]);

        // Mock request attribute
        request()->attributes->set('idempotency_key', $idempotencyKey);

        $payload = $this->getPayload();
        $result = $this->controller->processTransfer($payload);

        $this->assertTrue($result['success']);
        $this->assertEquals('Transaction already processed successfully', $result['message']);
        $this->assertEquals('TX_EXISTING_123', $result['data']['transaction_reference']);

        // Ensure no new transaction logs or debits occurred
        $this->assertEquals(10000.00, $this->wallet->fresh()->amount);
        $this->assertDatabaseCount('transaction_logs', 1);
    }

    /** @test */
    public function it_blocks_self_transfers()
    {
        // Try transferring to the user's own virtual account
        $payload = $this->getPayload([
            'account_number' => '9900112233'
        ]);

        $result = $this->controller->processTransfer($payload);

        $this->assertFalse($result['success']);
        $this->assertEquals('Self transfer is prohibited', $result['message']);
    }


    /** @test */
    public function it_accurately_records_amount_before_and_amount_after_balances_on_successful_transfer()
    {
        // Set initial wallet balance to 10,000 NGN
        $startingBalance = 10000.00;
        $this->wallet->update(['amount' => $startingBalance]);

        $transferAmount = 2000.00;
        $payload = $this->getPayload(['amount' => $transferAmount]);

        $this->apiServiceMock->shouldReceive('nameEnquiry')->andReturn([
            'data' => [
                'sessionId' => 'SESS_BALANCE_CHECK',
                'accountName' => 'Jane Doe'
            ]
        ]);

        $this->apiServiceMock->shouldReceive('executeTransfer')->andReturn([
            'statusCode' => 200,
            'data' => [
                'sessionId' => 'SESS_BALANCE_CHECK',
                'status' => 'COMPLETED',
                'transactionReference' => 'SH_REF_BALANCE_TEST'
            ]
        ]);

        $result = $this->controller->processTransfer($payload);

        $this->assertTrue($result['success']);

        $expectedBalanceAfter = $startingBalance - $transferAmount; // 8000.00

        // 1. Verify main transfer transaction log balance tracking
        $this->assertDatabaseHas('transaction_logs', [
            'user_id'       => $this->user->id,
            'amount'        => $transferAmount,
            'category'      => 'external_bank_transfer',
            'status'        => 'success',
            'amount_before' => $startingBalance,      // 10000.00
            'amount_after'  => $expectedBalanceAfter, // 8000.00
        ]);

        // 2. Verify current wallet balance matches the final amount_after
        $this->assertEquals($expectedBalanceAfter, $this->wallet->fresh()->amount);
    }

    /** @test */
    public function it_accurately_records_amount_before_and_amount_after_balances_on_failed_transfer_refund()
    {
        $startingBalance = 10000.00;
        $this->wallet->update(['amount' => $startingBalance]);

        $transferAmount = 3000.00;
        $payload = $this->getPayload(['amount' => $transferAmount]);

        $this->apiServiceMock->shouldReceive('nameEnquiry')->andReturn([
            'data' => ['sessionId' => 'SESS_FAIL_TEST']
        ]);

        // Mock a 422 provider error -> Triggers instant refund
        $this->apiServiceMock->shouldReceive('executeTransfer')->andReturn([
            'statusCode' => 422,
            'message' => 'Invalid destination account'
        ]);

        $result = $this->controller->processTransfer($payload);

        $this->assertFalse($result['success']);

        // Since the provider rejected the transaction and the refund executed:
        // amount_before and amount_after on the failed log reflect the restored balance (10000.00)
        $this->assertDatabaseHas('transaction_logs', [
            'user_id'       => $this->user->id,
            'amount'        => $transferAmount,
            'category'      => 'external_bank_transfer',
            'status'        => 'failed',
            'amount_before' => $startingBalance, // 10000.00
            'amount_after'  => $startingBalance, // 10000.00 (refund restored balance)
        ]);

        // Wallet stays at original balance
        $this->assertEquals($startingBalance, $this->wallet->fresh()->amount);
    }
}
