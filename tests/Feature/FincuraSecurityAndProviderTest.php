<?php

namespace Tests\Feature;

use App\Http\Controllers\v1\Admin\ProviderManagementController;
use App\Models\Settings;
use App\Models\User;
use App\Models\Wallet;
use App\Services\NombaService;
use App\Services\PaymentVendingService;
use App\Services\SafeHavenApiService;
use App\Services\SafeHavenBillService;
use App\Services\VendingService;
use App\Services\VtPassService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Tests\TestCase;

class FincuraSecurityAndProviderTest extends TestCase
{
    public function test_dojah_webhook_rejects_missing_or_invalid_signature_fail_closed(): void
    {
        Config::set('services.dojah.webhook_secret', 'test-dojah-secret');

        $payload = [
            'verification_status' => 'Completed',
            'metadata' => [
                'user_id' => 999999,
                'email'   => 'attacker@example.com',
                'tier'    => 'tier_3',
            ],
        ];

        // Missing signature -> 401
        $this->postJson('/api/webhook/kyc', $payload)->assertStatus(401);

        // Wrong signature -> 401
        $this->withHeaders(['X-Dojah-Signature' => 'invalid-signature'])
            ->postJson('/api/webhook/kyc', $payload)
            ->assertStatus(401);

        // Empty secret configured -> fail closed (401)
        Config::set('services.dojah.webhook_secret', '');
        Config::set('services.dojah.sec_key', '');
        $this->postJson('/api/webhook/kyc', $payload)->assertStatus(401);
    }

    public function test_vtpass_webhook_fails_closed_when_secret_is_empty_or_invalid(): void
    {
        $payload = [
            'type' => 'transaction-update',
            'data' => ['requestId' => 'req-123'],
        ];

        // Empty secret -> fail closed (401)
        Config::set('services.vtpass.webhook_secret', '');
        $this->postJson('/api/webhook/verify-vtu-bills', $payload)->assertStatus(401);

        // Configured secret with wrong header -> 401
        Config::set('services.vtpass.webhook_secret', 'vtpass-secret-123');
        $this->withHeaders(['X-VTpass-Webhook-Secret' => 'wrong-secret'])
            ->postJson('/api/webhook/verify-vtu-bills', $payload)
            ->assertStatus(401);
    }

    public function test_debug_migrate_route_is_removed(): void
    {
        $this->get('/migrate')->assertStatus(404);
        $this->get('/test-sync')->assertStatus(404);
    }

    public function test_removed_out_of_scope_routes_return_404(): void
    {
        $this->postJson('/api/webhook/paystack', [])->assertStatus(404);
        $this->postJson('/api/webhook/9psb', [])->assertStatus(404);
        $this->postJson('/api/webhook/redbiller', [])->assertStatus(404);
        $this->postJson('/api/webhook/esim', [])->assertStatus(404);
        $this->getJson('/api/betting/verify-transaction/ref-123')->assertStatus(404);
    }

    public function test_user_serialization_hides_pin_and_otp(): void
    {
        $user = new User();
        $user->forceFill([
            'first_name' => 'Ada',
            'email'      => 'ada@fincura.test',
            'password'   => 'hashed-password',
            'pin'        => 'hashed-pin',
            'otp'        => '123456',
        ]);

        $serialized = $user->toArray();

        $this->assertArrayNotHasKey('password', $serialized);
        $this->assertArrayNotHasKey('pin', $serialized);
        $this->assertArrayNotHasKey('otp', $serialized);
    }

    public function test_wallet_credit_recipient_rejects_non_positive_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Wallet::credit_recipient(0, 1);
    }

    public function test_manage_providers_blocks_guests(): void
    {
        $this->getJson('/admin/providers')->assertStatus(401);
        $this->postJson('/admin/providers/update', [
            'domain'   => 'payment',
            'provider' => 'nomba',
        ])->assertStatus(401);
    }

    public function test_payment_vending_service_resolves_providers_lazily_and_rejects_unsupported(): void
    {
        $safeHavenInstantiated = false;
        $nombaInstantiated = false;

        $this->app->bind(SafeHavenApiService::class, function () use (&$safeHavenInstantiated) {
            $safeHavenInstantiated = true;
            return new \stdClass();
        });

        $this->app->bind(NombaService::class, function () use (&$nombaInstantiated) {
            $nombaInstantiated = true;
            return new \stdClass();
        });

        // Constructing PaymentVendingService must NOT instantiate any provider
        $router = new PaymentVendingService();
        $this->assertFalse($safeHavenInstantiated);
        $this->assertFalse($nombaInstantiated);

        // Resolving 'safehaven' must only instantiate SafeHaven
        $router->resolveProvider('safehaven');
        $this->assertTrue($safeHavenInstantiated);
        $this->assertFalse($nombaInstantiated);

        // Unsupported provider (e.g. removed paystack / 9psb) must fail safely
        $this->expectException(InvalidArgumentException::class);
        $router->resolveProvider('paystack');
    }

    public function test_bill_vending_service_resolves_providers_lazily_and_rejects_unsupported(): void
    {
        $vtpassInstantiated = false;
        $safeHavenBillInstantiated = false;

        $this->app->bind(VtPassService::class, function () use (&$vtpassInstantiated) {
            $vtpassInstantiated = true;
            return new \stdClass();
        });

        $this->app->bind(SafeHavenBillService::class, function () use (&$safeHavenBillInstantiated) {
            $safeHavenBillInstantiated = true;
            return new \stdClass();
        });

        // Constructing VendingService must NOT instantiate any bill provider
        $vending = new VendingService();
        $this->assertFalse($vtpassInstantiated);
        $this->assertFalse($safeHavenBillInstantiated);

        // Resolving 'vtpass' must only instantiate VtPassService
        $this->assertNotNull($vending->resolveVendingService('vtpass'));
        $this->assertTrue($vtpassInstantiated);
        $this->assertFalse($safeHavenBillInstantiated);

        // Removed 9psb must return null
        $this->assertNull($vending->resolveVendingService('9psb'));
    }

    public function test_payment_vending_service_normalizes_banks_and_account_resolution_contracts(): void
    {
        $router = new PaymentVendingService();

        $safeHavenBanks = new JsonResponse([
            'status' => true,
            'data'   => [
                ['bankName' => 'Access Bank', 'nipCode' => '044', 'logoImage' => 'https://example.com/access.png'],
            ],
        ]);

        $normalized = $router->normalizeBanksResponse($safeHavenBanks, 'safehaven')->getData(true);
        $this->assertTrue($normalized['status']);
        $this->assertSame('safehaven', $normalized['provider']);
        $this->assertSame([
            'name' => 'Access Bank',
            'code' => '044',
            'logo' => 'https://example.com/access.png',
        ], $normalized['data'][0]);

        $nombaAccount = new JsonResponse([
            'success' => true,
            'data'    => [
                'accountNumber' => '0123456789',
                'accountName'   => 'ADA LOVELACE',
                'bankCode'      => '044',
            ],
        ]);

        $resolved = $router->normalizeResolveAccountResponse($nombaAccount, 'nomba')->getData(true);
        $this->assertTrue($resolved['status']);
        $this->assertSame('nomba', $resolved['provider']);
        $this->assertSame([
            'account_number' => '0123456789',
            'account_name'   => 'ADA LOVELACE',
            'bank_code'      => '044',
        ], $resolved['data']);
    }

    public function test_provider_management_allowlist_contains_only_approved_providers(): void
    {
        $this->assertSame(['safehaven', 'nomba', 'korapay'], array_keys(ProviderManagementController::DOMAINS['payment']['providers']));
        $this->assertSame(['vtpass', 'safehaven'], array_keys(ProviderManagementController::DOMAINS['bills']['providers']));
    }

    public function test_nomba_wallet_transfer_balance_check_rejects_insufficient_funds(): void
    {
        $service = new \App\Services\NombaWalletTransferService();
        $user = new User();
        $wallet = new Wallet();
        $wallet->forceFill(['amount' => '100.00']);

        // Previously returned $wallet->amount (truthy for any non-zero balance!)
        $this->assertFalse($service->validateSufficientBalance($user, 500.00, $wallet));
        $this->assertFalse($service->validateSufficientBalance($user, 0.00, $wallet));
        $this->assertFalse($service->validateSufficientBalance($user, -10.00, $wallet));
        $this->assertTrue($service->validateSufficientBalance($user, 100.00, $wallet));
        $this->assertTrue($service->validateSufficientBalance($user, 99.99, $wallet));
    }

    public function test_no_direct_env_or_getenv_calls_exist_in_app_or_routes_for_config_cache_safety(): void
    {
        $directories = [base_path('app'), base_path('routes')];
        $violations = [];

        foreach ($directories as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $contents = file_get_contents($file->getPathname());
                $lines = explode("\n", (string) $contents);
                foreach ($lines as $idx => $line) {
                    $trimmed = ltrim($line);
                    if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '*')) {
                        continue;
                    }
                    if (preg_match('/\b(env|getenv)\s*\(/', $trimmed)) {
                        $violations[] = $file->getPathname() . ':' . ($idx + 1);
                    }
                }
            }
        }

        $this->assertSame([], $violations, 'Direct env()/getenv() calls break config:cache: ' . implode(', ', $violations));
    }

    public function test_ncwallet_controller_and_korapay_reconcile_command_resolve_cleanly(): void
    {
        $ncWallet = app(\App\Http\Controllers\v1\Betting\NCWalletController::class);
        $this->assertInstanceOf(\App\Http\Controllers\v1\Betting\NCWalletController::class, $ncWallet);

        $airtime = new \App\Models\AirtimeToCash();
        $this->assertNotEmpty($airtime->getFillable());

        $commands = \Illuminate\Support\Facades\Artisan::all();
        $this->assertArrayHasKey('korapay:reconcile-payouts', $commands);
    }

    public function test_public_fcm_debug_notification_route_and_view_are_removed_and_do_not_expose_server_key(): void
    {
        $response = $this->get('/notification');
        $response->assertNotFound();
        $this->assertStringNotContainsString('const serverKey', (string) $response->getContent());
        $this->assertFileDoesNotExist(resource_path('views/notification.blade.php'));
    }
}
