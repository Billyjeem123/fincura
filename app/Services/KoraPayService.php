<?php

namespace App\Services;

use App\Models\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class KoraPayService
{
    /**
     * Supported NGN Virtual Bank Account bank codes from docs/korapay/virtual-accout.md.
     */
    public const SUPPORTED_VBA_BANKS = [
        '070'    => 'Fidelity Bank',
        '035'    => 'Wema Bank',
        '033'    => 'UBA',
        '103'    => 'Globus Bank',
        '090405' => 'Moniepoint',
        '107'    => 'Optimus Bank',
        '104'    => 'Parallex Bank',
        '214'    => 'FCMB',
        '000'    => 'Sandbox Test Bank',
    ];

    /**
     * Definitive pre-initiation payout errors from docs/korapay/errors.md.
     * Any other failure (5xx, timeout, network error) is treated as ambiguous and left processing.
     */
    private const PRE_INITIATION_REJECTION_MESSAGES = [
        'Unable to resolve bank account.',
        'Invalid account.',
        'Invalid bank provided.',
        'Insufficient funds in disbursement wallet',
        'Duplicate Transaction Reference. Please use a unique reference',
    ];

    private string $baseUrl;
    private string $secretKey;
    private string $publicKey;
    private int $timeout;

    public function __construct()
    {
        $this->baseUrl   = rtrim((string) config('services.korapay.base_url', 'https://api.korapay.com'), '/');
        $this->secretKey = (string) config('services.korapay.secret_key', '');
        $this->publicKey = (string) config('services.korapay.public_key', '');
        $this->timeout   = (int) config('services.korapay.timeout', 30);
    }

    public function getConfiguredVbaBankCode(): string
    {
        $code = (string) Settings::get(
            'korapay_vba_bank_code',
            (string) config('services.korapay.vba_bank_code', '070')
        );

        return array_key_exists($code, self::SUPPORTED_VBA_BANKS) ? $code : '070';
    }

    /**
     * GET /merchant/api/v1/misc/banks (Bearer public_key)
     */
    public function listBanks(string $countryCode = 'NG'): array
    {
        $this->assertKeyConfigured($this->publicKey, 'public_key');

        $response = Http::timeout($this->timeout)
            ->withToken($this->publicKey)
            ->acceptJson()
            ->get("{$this->baseUrl}/merchant/api/v1/misc/banks", [
                'countryCode' => $countryCode,
            ]);

        return $this->parseResponse($response, 'list_banks');
    }

    /**
     * POST /merchant/api/v1/misc/banks/resolve (Bearer public_key)
     */
    public function resolveBankAccount(string $bankCode, string $accountNumber, string $currency = 'NGN'): array
    {
        $this->assertKeyConfigured($this->publicKey, 'public_key');

        $response = Http::timeout($this->timeout)
            ->withToken($this->publicKey)
            ->acceptJson()
            ->post("{$this->baseUrl}/merchant/api/v1/misc/banks/resolve", [
                'bank'     => $bankCode,
                'account'  => $accountNumber,
                'currency' => $currency,
            ]);

        return $this->parseResponse($response, 'resolve_bank_account');
    }

    /**
     * POST /merchant/api/v1/transactions/disburse (Bearer secret_key)
     * Distinguishes definitive pre-initiation rejections from timeouts/ambiguous outcomes.
     */
    public function disburseToBank(array $payload): array
    {
        $this->assertKeyConfigured($this->secretKey, 'secret_key');

        try {
            $response = Http::timeout($this->timeout)
                ->withToken($this->secretKey)
                ->acceptJson()
                ->post("{$this->baseUrl}/merchant/api/v1/transactions/disburse", [
                    'reference'   => $payload['reference'],
                    'destination' => [
                        'type'         => 'bank_account',
                        'amount'       => (string) $payload['amount'],
                        'currency'     => $payload['currency'] ?? 'NGN',
                        'narration'    => $payload['narration'] ?? 'Fincura Bank Transfer',
                        'bank_account' => [
                            'bank'    => $payload['bank_code'],
                            'account' => $payload['account_number'],
                        ],
                        'customer'     => [
                            'name'  => $payload['customer_name'],
                            'email' => $payload['customer_email'],
                        ],
                    ],
                ]);

            $body = $response->json() ?? [];
            $message = (string) ($body['message'] ?? '');

            if ($response->successful() && ($body['status'] ?? false) === true) {
                return [
                    'status'              => true,
                    'ambiguous'           => false,
                    'definitive_failure'  => false,
                    'message'             => $message ?: 'Transfer initiated successfully',
                    'data'                => $body['data'] ?? [],
                ];
            }

            // 5xx or Internal Server Error -> ambiguous (never auto-refund)
            if ($response->serverError() || stripos($message, 'Internal Server Error') !== false) {
                Log::channel('korapay')->warning('KoraPay payout returned ambiguous server error', [
                    'reference'   => $payload['reference'],
                    'http_status' => $response->status(),
                ]);

                return [
                    'status'             => false,
                    'ambiguous'          => true,
                    'definitive_failure' => false,
                    'message'            => 'Transfer is being processed. Please check status shortly.',
                    'data'               => $body['data'] ?? [],
                ];
            }

            $isPreInitiationFailure = $response->clientError() && $this->isPreInitiationRejection($message);

            Log::channel('korapay')->warning('KoraPay payout rejected', [
                'reference'          => $payload['reference'],
                'http_status'        => $response->status(),
                'definitive_failure' => $isPreInitiationFailure,
                'message'            => $message,
            ]);

            return [
                'status'             => false,
                'ambiguous'          => !$isPreInitiationFailure,
                'definitive_failure' => $isPreInitiationFailure,
                'message'            => $message ?: 'Transfer failed',
                'data'               => $body['data'] ?? [],
            ];
        } catch (ConnectionException $e) {
            Log::channel('korapay')->error('KoraPay payout timeout/connection error', [
                'reference' => $payload['reference'],
                'error'     => $e->getMessage(),
            ]);

            return [
                'status'             => false,
                'ambiguous'          => true,
                'definitive_failure' => false,
                'message'            => 'Transfer request timed out and is pending reconciliation.',
                'data'               => [],
            ];
        }
    }

    /**
     * GET /merchant/api/v1/transactions/:transactionReference (Bearer secret_key)
     */
    public function verifyPayout(string $reference): array
    {
        $this->assertKeyConfigured($this->secretKey, 'secret_key');

        $response = Http::timeout($this->timeout)
            ->withToken($this->secretKey)
            ->acceptJson()
            ->get("{$this->baseUrl}/merchant/api/v1/transactions/" . urlencode($reference));

        return $this->parseResponse($response, 'verify_payout');
    }

    /**
     * POST /merchant/api/v1/virtual-bank-account (Bearer secret_key)
     */
    public function createVirtualBankAccount(array $payload): array
    {
        $this->assertKeyConfigured($this->secretKey, 'secret_key');

        $body = [
            'account_name'      => $payload['account_name'],
            'account_reference' => $payload['account_reference'],
            'permanent'         => true,
            'bank_code'         => $payload['bank_code'] ?? $this->getConfiguredVbaBankCode(),
            'customer'          => [
                'name'  => $payload['customer_name'],
                'email' => $payload['customer_email'] ?? null,
            ],
            'kyc'               => array_filter([
                'bvn' => $payload['bvn'] ?? null,
                'nin' => $payload['nin'] ?? null,
            ]),
        ];

        $response = Http::timeout($this->timeout)
            ->withToken($this->secretKey)
            ->acceptJson()
            ->post("{$this->baseUrl}/merchant/api/v1/virtual-bank-account", $body);

        return $this->parseResponse($response, 'create_virtual_bank_account');
    }

    /**
     * GET /merchant/api/v1/virtual-bank-account/:accountReference (Bearer secret_key)
     */
    public function getVirtualBankAccount(string $accountReference): array
    {
        $this->assertKeyConfigured($this->secretKey, 'secret_key');

        $response = Http::timeout($this->timeout)
            ->withToken($this->secretKey)
            ->acceptJson()
            ->get("{$this->baseUrl}/merchant/api/v1/virtual-bank-account/" . urlencode($accountReference));

        return $this->parseResponse($response, 'get_virtual_bank_account');
    }

    /**
     * GET /merchant/api/v1/charges/:reference (Bearer secret_key)
     */
    public function verifyCharge(string $reference): array
    {
        $this->assertKeyConfigured($this->secretKey, 'secret_key');

        $response = Http::timeout($this->timeout)
            ->withToken($this->secretKey)
            ->acceptJson()
            ->get("{$this->baseUrl}/merchant/api/v1/charges/" . urlencode($reference));

        return $this->parseResponse($response, 'verify_charge');
    }

    private function isPreInitiationRejection(string $message): bool
    {
        foreach (self::PRE_INITIATION_REJECTION_MESSAGES as $known) {
            if (stripos($message, $known) !== false) {
                return true;
            }
        }

        return false;
    }

    private function assertKeyConfigured(string $key, string $label): void
    {
        if ($key === '') {
            throw new RuntimeException("KoraPay {$label} is not configured.");
        }
    }

    private function parseResponse($response, string $operation): array
    {
        $body = $response->json() ?? [];
        $ok = $response->successful() && (($body['status'] ?? false) === true);

        if (!$ok) {
            Log::channel('korapay')->warning("KoraPay {$operation} failed", [
                'http_status' => $response->status(),
                'message'     => $body['message'] ?? 'Unknown error',
            ]);
        }

        return [
            'status'  => $ok,
            'message' => (string) ($body['message'] ?? ($ok ? 'Successful' : 'KoraPay request failed')),
            'data'    => $body['data'] ?? [],
        ];
    }
}
