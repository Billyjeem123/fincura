<?php

namespace Tests\Feature\Safehaven;

use App\Events\InitialBalanceTransferTriggered;
use App\Listeners\ProcessInitialTransfer;
use App\Models\Admin;
use App\Models\FinancialDiscrepancy;
use App\Models\MigrationRefunds;
use App\Models\Settings;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Notifications\AdminBalanceMigrationFailedNotification;
use App\Services\NombaService;
use App\Services\SafeHavenSettlementService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Mockery;
use Tests\TestCase;

class BalanceMigrationFailureAndRetryTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.name' => 'BillVault']);
    }

    private function fakeResponse(int $status, array $body): ClientResponse
    {
        return new ClientResponse(
            new Psr7Response($status, ['Content-Type' => 'application/json'], json_encode($body))
        );
    }

    public function test_insufficient_nomba_funds_alerts_admins_blocks_spends_and_retries_cleanly(): void
    {
        Notification::fake();

        $uniq = Str::lower(Str::random(6));
        $user = User::create([
            'first_name'                      => 'Maryann',
            'last_name'                       => 'Albert',
            'username'                        => 'maryann_' . $uniq,
            'email'                           => "maryann.{$uniq}@example.test",
            'phone'                           => '08012345678',
            'password'                        => Hash::make('Secret123!'),
            'pin'                             => Hash::make('1234'),
            'role'                            => 'user',
            'kyc_status'                      => 'verified',
            'kyc_type'                        => 'bvn',
            'account_level'                   => 'tier_1',
            'is_active'                       => 1,
            'has_received_migration_transfer' => false,
        ]);

        $wallet = Wallet::create([
            'user_id' => $user->id,
            'amount'  => 2500.00,
            'status'  => 'active',
        ]);

        $account = VirtualAccount::create([
            'user_id'        => $user->id,
            'wallet_id'      => $wallet->id,
            'account_number' => '8022334455',
            'account_name'   => 'MARYANN ALBERT',
            'bank_name'      => 'Safe Haven MFB',
            'provider'       => 'safehaven',
            'raw_response'   => ['_id' => '6ad6a425eff9ca9da02ec888'],
        ]);

        Cache::forget("migration_fail_alert:{$user->id}");
        Settings::set('admin_alert_email', 'alerts@billvault.test');

        // Attempt 1: Nomba lookup succeeds, transfer fails with HTTP 400 "No sufficient funds"
        $nombaMock1 = Mockery::mock(NombaService::class);
        $nombaMock1->shouldReceive('makeAuthenticatedRequest')
            ->with('POST', '/transfers/bank/lookup', Mockery::any())
            ->once()
            ->andReturn($this->fakeResponse(200, [
                'code' => '00',
                'data' => ['accountName' => 'MARYANN ALBERT'],
            ]));
        $nombaMock1->shouldReceive('makeAuthenticatedRequest')
            ->with('POST', '/transfers/bank', Mockery::any())
            ->once()
            ->andReturn($this->fakeResponse(400, [
                'statusCode'   => 400,
                'responseCode' => '51',
                'message'      => 'No sufficient funds',
            ]));
        $this->app->instance(NombaService::class, $nombaMock1);

        (new ProcessInitialTransfer())->handle(new InitialBalanceTransferTriggered($user, $account));

        // 1. User NOT marked migrated; MigrationRefunds + FinancialDiscrepancy recorded; admins alerted
        $this->assertFalse((bool) $user->fresh()->has_received_migration_transfer);
        $this->assertDatabaseHas('migration_refunds', [
            'user_id' => $user->id,
            'status'  => 'pending',
        ]);
        $this->assertDatabaseHas('financial_discrepancies', [
            'user_id'          => $user->id,
            'discrepancy_type' => 'balance_migration_failed',
            'status'           => 'open',
        ]);
        Notification::assertSentOnDemand(AdminBalanceMigrationFailedNotification::class, function ($n, $channels, $notifiable) use ($user) {
            return ($notifiable->routes['mail'] ?? null) === 'alerts@billvault.test'
                && $n->user->id === $user->id
                && $n->isInsufficientFunds === true;
        });

        // 2. SafeHaven liquidity check returns friendly pending-migration message
        $liquidity = app(SafeHavenSettlementService::class)->verifyVirtualAccountLiquidity(
            $account,
            '2500.00',
            'bill',
            $user->fresh()
        );
        $this->assertFalse($liquidity['sufficient']);
        $this->assertSame('migration_pending', $liquidity['reason']);

        // Attempt 2: Nomba is now funded -> retry command succeeds and resolves everything
        $nombaMock2 = Mockery::mock(NombaService::class);
        $nombaMock2->shouldReceive('makeAuthenticatedRequest')
            ->with('POST', '/transfers/bank/lookup', Mockery::any())
            ->once()
            ->andReturn($this->fakeResponse(200, [
                'code' => '00',
                'data' => ['accountName' => 'MARYANN ALBERT'],
            ]));
        $nombaMock2->shouldReceive('makeAuthenticatedRequest')
            ->with('POST', '/transfers/bank', Mockery::any())
            ->once()
            ->andReturn($this->fakeResponse(200, [
                'code' => '00',
                'data' => ['id' => 'nomba-order-123'],
            ]));
        $this->app->instance(NombaService::class, $nombaMock2);

        $exitCode = Artisan::call('migrations:retry-failed', ['--user' => $user->id]);
        $this->assertSame(0, $exitCode);

        $this->assertTrue((bool) $user->fresh()->has_received_migration_transfer);
        $this->assertDatabaseMissing('migration_refunds', [
            'user_id' => $user->id,
            'status'  => 'pending',
        ]);
        $this->assertDatabaseHas('migration_refunds', [
            'user_id' => $user->id,
            'status'  => 'completed',
        ]);
        $this->assertDatabaseHas('financial_discrepancies', [
            'user_id'          => $user->id,
            'discrepancy_type' => 'balance_migration_failed',
            'status'           => 'resolved',
        ]);

        // Attempt 3: Re-running retry command must NOT trigger a duplicate transfer
        $nombaMock3 = Mockery::mock(NombaService::class);
        $nombaMock3->shouldNotReceive('makeAuthenticatedRequest');
        $this->app->instance(NombaService::class, $nombaMock3);

        Artisan::call('migrations:retry-failed', ['--user' => $user->id]);
    }
}
