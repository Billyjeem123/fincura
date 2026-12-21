<?php

namespace App\Services;

use App\Http\Controllers\v1\Payment\KoraPayController;
use App\Http\Controllers\v1\Payment\NombaController;
use App\Http\Controllers\v1\Payment\NombaTransferController;
use App\Http\Controllers\v1\Payment\SafeHavenController;
use App\Http\Controllers\v1\Payment\SafeHavenTransferController;
use App\Models\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PaymentVendingService
{
    /**
     * Allowlisted payment providers for Fincura.
     * Resolved lazily via app($class) — never eagerly instantiated.
     */
    public const PROVIDERS = [
        'safehaven' => SafeHavenApiService::class,
        'nomba'     => NombaService::class,
        'korapay'   => KoraPayService::class,
    ];

    private const BANK_CONTROLLERS = [
        'safehaven' => SafeHavenController::class,
        'nomba'     => NombaController::class,
        'korapay'   => KoraPayController::class,
    ];

    private const TRANSFER_CONTROLLERS = [
        'safehaven' => SafeHavenTransferController::class,
        'nomba'     => NombaTransferController::class,
        'korapay'   => KoraPayController::class,
    ];

    public function __construct()
    {
        // Zero eager provider instantiation.
    }

    /**
     * Return the active payment provider key from trusted server-side settings.
     * Fails safely with InvalidArgumentException if an unsupported provider is configured.
     */
    public function activeProvider(): string
    {
        $configured = strtolower(trim((string) Settings::get('preferred_provider', 'safehaven')));

        if (!array_key_exists($configured, self::PROVIDERS)) {
            throw new InvalidArgumentException("Unsupported payment provider configured: [{$configured}].");
        }

        return $configured;
    }

    /**
     * Lazily resolve the active provider's underlying service from the container.
     */
    public function resolveProvider(?string $providerKey = null): object
    {
        $key = $providerKey !== null ? strtolower(trim($providerKey)) : $this->activeProvider();
        $class = self::PROVIDERS[$key] ?? null;

        if ($class === null) {
            throw new InvalidArgumentException("Unsupported payment provider: [{$key}].");
        }

        return app($class);
    }

    public function getBanks(): JsonResponse
    {
        $provider = $this->activeProvider();
        $controller = app(self::BANK_CONTROLLERS[$provider]);
        $rawResponse = $controller->getBanks();

        return $this->normalizeBanksResponse($rawResponse, $provider);
    }

    public function resolveAccount(Request $request): JsonResponse
    {
        $provider = $this->activeProvider();
        $controller = app(self::BANK_CONTROLLERS[$provider]);
        $rawResponse = $controller->resolveAccount($request);

        return $this->normalizeResolveAccountResponse($rawResponse, $provider);
    }

    public function transferToBank(Request $request): JsonResponse
    {
        $provider = $this->activeProvider();
        $controller = app(self::TRANSFER_CONTROLLERS[$provider]);

        return $controller->transferToBank($request);
    }

    /**
     * Normalize bank list responses across SafeHaven & Nomba into a consistent contract.
     */
    public function normalizeBanksResponse(JsonResponse $response, string $provider): JsonResponse
    {
        $payload = $response->getData(true);
        $status = (bool) ($payload['status'] ?? $payload['success'] ?? ($response->getStatusCode() < 400));
        $rawBanks = $payload['data'] ?? $payload['banks'] ?? [];

        if (!is_array($rawBanks)) {
            $rawBanks = [];
        }

        $banks = array_values(array_map(function ($bank) {
            if (!is_array($bank)) {
                return ['name' => (string) $bank, 'code' => '', 'logo' => null];
            }

            return [
                'name' => $bank['name'] ?? $bank['bankName'] ?? $bank['bank_name'] ?? '',
                'code' => $bank['code'] ?? $bank['bankCode'] ?? $bank['bank_code'] ?? $bank['nipCode'] ?? '',
                'logo' => $bank['logo'] ?? $bank['logoImage'] ?? null,
            ];
        }, $rawBanks));

        return response()->json([
            'status'   => $status,
            'message'  => $payload['message'] ?? ($status ? 'Banks retrieved successfully' : 'Failed to retrieve banks'),
            'provider' => $provider,
            'data'     => $banks,
        ], $response->getStatusCode());
    }

    /**
     * Normalize account resolution responses across SafeHaven & Nomba.
     */
    public function normalizeResolveAccountResponse(JsonResponse $response, string $provider): JsonResponse
    {
        $payload = $response->getData(true);
        $status = (bool) ($payload['status'] ?? $payload['success'] ?? ($response->getStatusCode() < 400));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        return response()->json([
            'status'   => $status,
            'message'  => $payload['message'] ?? ($status ? 'Account resolved successfully' : 'Unable to resolve account'),
            'provider' => $provider,
            'data'     => [
                'account_number' => $data['account_number'] ?? $data['accountNumber'] ?? null,
                'account_name'   => $data['account_name'] ?? $data['accountName'] ?? null,
                'bank_code'      => $data['bank_code'] ?? $data['bankCode'] ?? null,
            ],
        ], $response->getStatusCode());
    }
}
