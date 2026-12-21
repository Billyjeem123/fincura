<?php

namespace Tests\Feature;

use App\Models\Tier;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class TierLimitsTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUserWithTier(string $tierName, float $walletBalance, ?float $dailyLimit, ?float $maxWalletBalance): array
    {
        $tier = Tier::updateOrCreate(
            ['name' => $tierName],
            [
                'daily_limit'    => $dailyLimit,
                'wallet_balance' => $maxWalletBalance,
            ]
        );

        $uniq = Str::lower(Str::random(6));
        $user = User::create([
            'first_name'    => 'Test',
            'last_name'     => 'User',
            'username'      => 'tier_' . $uniq,
            'email'         => "tier.{$uniq}@example.test",
            'phone'         => '08012345678',
            'password'      => Hash::make('Secret123!'),
            'pin'           => Hash::make('1234'),
            'role'          => 'user',
            'kyc_status'    => 'verified',
            'kyc_type'      => 'bvn',
            'account_level' => $tier->name,
            'is_active'     => 1,
        ]);

        $wallet = Wallet::create([
            'user_id' => $user->id,
            'amount'  => $walletBalance,
            'status'  => 'active',
        ]);

        return [$user->fresh(['tier', 'wallet']), $wallet];
    }

    public function test_blocks_when_wallet_balance_exceeds_tier_cap_and_prompts_upgrade(): void
    {
        [$user, $wallet] = $this->makeUserWithTier('tier_1', 350000.00, 50000.00, 300000.00);

        [$ok, $message, $meta] = TransactionLog::checkLimits($user, 5000.00, $wallet);

        $this->assertFalse($ok);
        $this->assertStringContainsString('upgrade your account tier', strtolower((string) $message));
        $this->assertSame('WALLET_BALANCE_LIMIT_EXCEEDED', $meta['error_code']);
        $this->assertTrue($meta['upgrade_required']);
    }

    public function test_blocks_when_daily_limit_exceeded_and_excludes_non_ngn_or_migration_debits(): void
    {
        [$user, $wallet] = $this->makeUserWithTier('tier_1', 100000.00, 50000.00, 300000.00);

        // Counted: ₦40,000 NGN debit today
        TransactionLog::create([
            'user_id'               => $user->id,
            'wallet_id'             => $wallet->id,
            'type'                  => 'debit',
            'category'              => 'external_bank_transfer',
            'amount'                => 40000.00,
            'charges'               => 0,
            'amount_before'         => 140000.00,
            'amount_after'          => 100000.00,
            'transaction_reference' => 'TX-NGN-' . Str::random(8),
            'status'                => 'successful',
            'provider'              => 'safehaven',
            'currency'              => 'NGN',
        ]);

        // Must NOT be counted: USD debit, balance migration, charges, failed debit
        foreach ([
            ['category' => 'virtual_card_funding', 'amount' => 50000.00, 'currency' => 'USD', 'status' => 'successful'],
            ['category' => 'initial_balance_migration', 'amount' => 108500.00, 'currency' => 'NGN', 'status' => 'successful'],
            ['category' => 'charges', 'amount' => 5000.00, 'currency' => 'NGN', 'status' => 'successful'],
            ['category' => 'external_bank_transfer', 'amount' => 25000.00, 'currency' => 'NGN', 'status' => 'failed'],
        ] as $row) {
            TransactionLog::create([
                'user_id'               => $user->id,
                'wallet_id'             => $wallet->id,
                'type'                  => 'debit',
                'category'              => $row['category'],
                'amount'                => $row['amount'],
                'charges'               => 0,
                'amount_before'         => 100000.00,
                'amount_after'          => 100000.00,
                'transaction_reference' => 'TX-IGN-' . Str::random(8),
                'status'                => $row['status'],
                'provider'              => 'safehaven',
                'currency'              => $row['currency'],
            ]);
        }

        // ₦10,000 remaining today -> ₦10,000 should pass
        [$okWithin, $msgWithin] = TransactionLog::checkLimits($user, 10000.00, $wallet);
        $this->assertTrue($okWithin);
        $this->assertNull($msgWithin);

        // ₦15,000 exceeds remaining ₦10,000 -> blocked with upgrade prompt
        [$okOver, $msgOver, $meta] = TransactionLog::checkLimits($user, 15000.00, $wallet);
        $this->assertFalse($okOver);
        $this->assertStringContainsString('upgrade your account tier', strtolower((string) $msgOver));
        $this->assertSame('DAILY_LIMIT_EXCEEDED', $meta['error_code']);
        $this->assertEquals(10000.00, $meta['remaining_quota']);
        $this->assertTrue($meta['upgrade_required']);
    }

    public function test_tier_3_has_infinite_wallet_balance_and_does_not_prompt_upgrade_on_daily_cap(): void
    {
        // Even if a stale wallet_balance number exists on tier_3, Tier 3 wallet balance is infinite
        [$user, $wallet] = $this->makeUserWithTier('tier_3', 500000000.00, 5000000.00, 1000000.00);

        // Within daily limit -> allowed despite ₦500M wallet balance
        [$okWithin, $msgWithin] = TransactionLog::checkLimits($user, 100000.00, $wallet);
        $this->assertTrue($okWithin);
        $this->assertNull($msgWithin);

        // Exceeding Tier 3 daily limit -> blocked with "try again tomorrow" (NOT upgrade prompt)
        [$okOver, $msgOver, $meta] = TransactionLog::checkLimits($user, 6000000.00, $wallet);
        $this->assertFalse($okOver);
        $this->assertStringContainsString('try again tomorrow', strtolower((string) $msgOver));
        $this->assertStringNotContainsString('upgrade', strtolower((string) $msgOver));
        $this->assertFalse($meta['upgrade_required']);
    }
}
