<?php

namespace Tests\Feature;

use App\Services\KoraPayService;
use App\Services\NombaService;
use App\Services\PaymentVendingService;
use App\Services\SafeHavenApiService;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KoraPayIntegrationTest extends TestCase
{
    public function test_korapay_webhook_fails_closed_when_secret_missing_or_signature_invalid(): void
    {
        $payload = [
            'event' => 'transfer.success',
            'data'  => [
                'reference' => 'FNC-KPY-TEST-1',
                'status'    => 'success',
                'amount'    => 1000,
                'fee'       => 15,
                'currency'  => 'NGN',
            ],
        ];

        // 1. Unconfigured secret -> 401
        Config::set('services.korapay.secret_key', '');
        $this->postJson('/api/webhook/korapay', $payload)->assertStatus(401);

        // 2. Missing signature header -> 401
        Config::set('services.korapay.secret_key', 'sk_test_fincura_secret');
        $this->postJson('/api/webhook/korapay', $payload)->assertStatus(401);

        // 3. Invalid signature -> 401
        $this->withHeaders(['x-korapay-signature' => 'bad-signature'])
            ->postJson('/api/webhook/korapay', $payload)
            ->assertStatus(401);
    }

    public function test_payment_vending_service_lazily_resolves_korapay_without_instantiating_others(): void
    {
        $safeHavenResolved = false;
        $nombaResolved = false;
        $koraPayResolved = false;

        $this->app->bind(SafeHavenApiService::class, function () use (&$safeHavenResolved) {
            $safeHavenResolved = true;
            return new \stdClass();
        });
        $this->app->bind(NombaService::class, function () use (&$nombaResolved) {
            $nombaResolved = true;
            return new \stdClass();
        });
        $this->app->bind(KoraPayService::class, function () use (&$koraPayResolved) {
            $koraPayResolved = true;
            return new \stdClass();
        });

        $router = new PaymentVendingService();
        $this->assertFalse($safeHavenResolved);
        $this->assertFalse($nombaResolved);
        $this->assertFalse($koraPayResolved);

        $router->resolveProvider('korapay');
        $this->assertTrue($koraPayResolved);
        $this->assertFalse($safeHavenResolved);
        $this->assertFalse($nombaResolved);
    }

    public function test_korapay_payout_distinguishes_ambiguous_server_error_from_definitive_rejection(): void
    {
        Config::set('services.korapay.base_url', 'https://api.korapay.com');
        Config::set('services.korapay.secret_key', 'sk_test_123');

        Http::fake([
            'api.korapay.com/merchant/api/v1/transactions/disburse' => Http::sequence()
                ->push(['status' => false, 'message' => 'Internal Server Error'], 500)
                ->push(['status' => false, 'message' => 'Invalid account.'], 400),
        ]);

        $service = new KoraPayService();
        $payload = [
            'reference'      => 'FNC-KPY-REF-1',
            'amount'         => '5000.00',
            'currency'       => 'NGN',
            'bank_code'      => '033',
            'account_number' => '0123456789',
            'customer_name'  => 'Ada Lovelace',
            'customer_email' => 'ada@fincura.test',
        ];

        // 500 Internal Server Error must be ambiguous (never auto-refund)
        $ambiguousResult = $service->disburseToBank($payload);
        $this->assertFalse($ambiguousResult['status']);
        $this->assertTrue($ambiguousResult['ambiguous']);
        $this->assertFalse($ambiguousResult['definitive_failure']);

        // 400 Invalid account. is a definitive pre-initiation failure
        $rejectedResult = $service->disburseToBank($payload);
        $this->assertFalse($rejectedResult['status']);
        $this->assertFalse($rejectedResult['ambiguous']);
        $this->assertTrue($rejectedResult['definitive_failure']);
    }

    public function test_korapay_uses_public_key_for_banks_and_secret_key_for_vba(): void
    {
        Config::set('services.korapay.base_url', 'https://api.korapay.com');
        Config::set('services.korapay.public_key', 'pk_test_abc');
        Config::set('services.korapay.secret_key', 'sk_test_xyz');
        Config::set('services.korapay.vba_bank_code', '000');

        Http::fake([
            'api.korapay.com/merchant/api/v1/misc/banks*' => Http::response([
                'status'  => true,
                'message' => 'Successful',
                'data'    => [['name' => 'UBA', 'code' => '033']],
            ], 200),
            'api.korapay.com/merchant/api/v1/virtual-bank-account' => Http::response([
                'status'  => true,
                'message' => 'Virtual bank account created successfully',
                'data'    => [
                    'account_number'    => '0657789765',
                    'account_name'      => 'Ada Lovelace',
                    'bank_code'         => '000',
                    'bank_name'         => 'Sandbox Test Bank',
                    'account_reference' => 'FNC-VBA-1',
                    'account_status'    => 'active',
                ],
            ], 200),
        ]);

        $service = new KoraPayService();
        $banks = $service->listBanks('NG');
        $this->assertTrue($banks['status']);

        $vba = $service->createVirtualBankAccount([
            'account_name'      => 'Ada Lovelace',
            'account_reference' => 'FNC-VBA-1',
            'bank_code'         => '000',
            'customer_name'     => 'Ada Lovelace',
            'customer_email'    => 'ada@fincura.test',
            'bvn'               => '12345678901',
        ]);
        $this->assertTrue($vba['status']);

        Http::assertSent(function (HttpClientRequest $req) {
            return str_contains($req->url(), '/misc/banks')
                && $req->hasHeader('Authorization', 'Bearer pk_test_abc');
        });

        Http::assertSent(function (HttpClientRequest $req) {
            return str_contains($req->url(), '/virtual-bank-account')
                && $req->hasHeader('Authorization', 'Bearer sk_test_xyz')
                && $req['bank_code'] === '000'
                && $req['permanent'] === true;
        });
    }

    public function test_korapay_notifications_render_blade_views_extending_email_main(): void
    {
        $user = new \App\Models\User();
        $user->forceFill(['first_name' => 'Ada', 'email' => 'ada@fincura.test']);

        $tx = new \App\Models\TransactionLog();
        $tx->forceFill([
            'amount'                => '25000.00',
            'transaction_reference' => 'KPY-PAY-999',
        ]);
        $tx->setRelation('user', $user);

        // 1. Virtual Deposit Funded Email View
        $funded = new \App\Notifications\KoraPayFundedWallet($tx, ['sender_name' => 'Chidi Okeke']);
        $this->assertSame(['mail', 'database'], $funded->via($user));
        $fundedMail = $funded->toMail($user);
        $this->assertSame('email.korapay_virtual_deposit_successful', $fundedMail->view);
        $renderedFunded = view($fundedMail->view, $fundedMail->viewData)->render();
        $this->assertStringContainsString('Chidi Okeke', $renderedFunded);
        $this->assertStringContainsString('25,000.00', $renderedFunded);

        // 2. Transfer Successful Email View
        $transferOk = new \App\Notifications\KoraPayTransferSuccessful($tx, ['recipient' => 'Grace Hopper']);
        $transferMail = $transferOk->toMail($user);
        $this->assertSame('email.korapay_transfer_successful', $transferMail->view);
        $renderedTransfer = view($transferMail->view, $transferMail->viewData)->render();
        $this->assertStringContainsString('Grace Hopper', $renderedTransfer);
        $this->assertStringContainsString('25,000.00', $renderedTransfer);

        // 3. Payout Failed Email View
        $payoutFailed = new \App\Notifications\KoraPayPayoutFailed($tx, ['recipient' => 'Grace Hopper']);
        $failedMail = $payoutFailed->toMail($user);
        $this->assertSame('email.korapay_payout_failed', $failedMail->view);
        $renderedFailed = view($failedMail->view, $failedMail->viewData)->render();
        $this->assertStringContainsString('refunded to your wallet', $renderedFailed);
        $this->assertStringContainsString('Grace Hopper', $renderedFailed);
    }

    public function test_korapay_webhook_tier_limit_check_detects_within_and_exceeding_tier_balance(): void
    {
        $controller = app(\App\Http\Controllers\v1\Webhook\KoraPayWebhookController::class);

        $user = new \App\Models\User();
        $user->forceFill(['id' => 42, 'first_name' => 'Ada']);

        $tier = new \App\Models\Tier();
        $tier->forceFill(['name' => 'Tier 1', 'wallet_balance' => '300000.00']);

        $wallet = new class extends \App\Models\Wallet {
            public bool $wasUpdatedToLocked = false;
            public function update(array $attributes = [], array $options = [])
            {
                if (($attributes['status'] ?? null) === 'locked' && ($attributes['has_exceeded_limit'] ?? false) === true) {
                    $this->wasUpdatedToLocked = true;
                }
                return true;
            }
        };
        $wallet->forceFill(['id' => 10, 'amount' => '250000.00']);

        $user->setRelation('tier', $tier);
        $user->setRelation('wallet', $wallet);

        // Deposit of 40,000 -> 290,000 <= 300,000 (within limit)
        $within = $controller->checkWalletTierLimit($user, '40000.00');
        $this->assertTrue($within['success']);
        $this->assertFalse($within['wallet_locked']);
        $this->assertSame('10000.00', $within['remaining_limit']);

        // Deposit of 60,000 -> 310,000 > 300,000 (exceeds Tier 1 limit -> locks wallet!)
        $exceeded = $controller->checkWalletTierLimit($user, '60000.00');
        $this->assertFalse($exceeded['success']);
        $this->assertTrue($exceeded['wallet_locked']);
        $this->assertTrue($wallet->wasUpdatedToLocked);
        $this->assertSame('10000.00', $exceeded['excess_amount']);
    }
}
