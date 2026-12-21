<?php
declare(strict_types=1);

namespace App\Services;

use App\Helpers\VirtualLogger;
use App\Models\TransactionLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;

final class InitializeStrollwallet
{
    private string $baseUrl;
    private ?string $publicKey;

    public function __construct(
        protected StrollWalletSettlementService $revenue
    ) {
        $this->baseUrl = config('services.strollwallet.base_url', 'https://ziiropay.com/api');
        $this->publicKey = config('services.strollwallet.public_key');
    }

    public function callProvider(string $endpoint, array $data = [], string $method = 'POST', bool $asForm = true): array
    {
        try {
            # Prevent redirect method downgrades (301/302 redirects converting POST to GET)
            $http = Http::acceptJson()->withOptions([
                'allow_redirects' => [
                    'strict' => true, # Preserves POST method upon redirects
                ],
            ]);

            $url    = $this->baseUrl . $endpoint;
            $method = strtoupper($method);

            # Only apply form-encoding to state-changing methods (POST, PUT, PATCH)
            if ($asForm && $method !== 'GET') {
                $http->asForm();
            }

            # Handle GET requests cleanly
            if ($method === 'GET') {
                $parsedUrl     = parse_url($url);
                $existingQuery = [];

                if (!empty($parsedUrl['query'])) {
                    parse_str($parsedUrl['query'], $existingQuery);
                }

                // Merge query string params with $data array
                $finalQueryParams = array_merge($existingQuery, $data);

                // Strip query string cleanly while removing trailing slashes on endpoint path
                $cleanPath = isset($parsedUrl['path']) ? rtrim($parsedUrl['path'], '/') : '';
                $baseUrl   = ($parsedUrl['scheme'] ?? 'https') . '://' . ($parsedUrl['host'] ?? '') . $cleanPath;

                $response = $http->get($baseUrl, $finalQueryParams);
            } else {
                $response = match ($method) {
                    'POST'  => empty($data) ? $http->withBody('', 'application/x-www-form-urlencoded')->post($url) : $http->post($url, $data),
                    'PATCH' => $http->patch($url, $data),
                    'PUT'   => $http->put($url, $data),
                    default => throw new \Exception("Unsupported HTTP method: {$method}")
                };
            }

            $responseData = $response->json() ?? [];

            if ($response->successful()) {
                return [
                    'success'     => true,
                    'data'        => $responseData,
                    'status_code' => $response->status()
                ];
            }

            # 1. Extract raw error string to catch provider balance/fund keywords
            $rawResponseBody = mb_strtolower($response->body());

            # 2. Extract detailed error message from nested response array structures
            $errorMessage = $responseData['message']
                ?? $responseData['data']['message']
                ?? $responseData['data']['full_response']['message']
                ?? $responseData['error']
                ?? $responseData['response']['message']
                ?? 'Unable to process request, try again later';

            # 3. Handle Provider Balance / Insufficient Settlement Errors globally without card-specific text
            if (
                str_contains($rawResponseBody, 'insufficient balance') ||
                str_contains($rawResponseBody, 'insufficient funds') ||
                str_contains($rawResponseBody, 'low balance')
            ) {
                $errorMessage = 'Provider settlement wallet balance is insufficient to complete request.';
            }

            return [
                'success'     => false,
                'message'     => $errorMessage,
                'errors'      => $responseData['errors'] ?? null,
                'data'        => $responseData,
                'status_code' => $response->status()
            ];
        } catch (\Exception $e) {
            VirtualLogger::log('Strowallet API call failed: ' . $e->getMessage());

            return [
                'success'     => false,
                'message'     => 'Unable to reach provider, please try again later',
                'status_code' => 500
            ];
        }
    }

    public function checkWithdrawalStatus(string $reference): array
    {
        try {
            $payload = [
                'public_key' => $this->publicKey,
                'reference' => $reference,
            ];

            if (($mode = $this->getStrowalletMode()) !== null) {
                $payload['mode'] = $mode;
            }

            $endpoint = '/bitvcard/fund-withdraw-nfccard/?' . http_build_query($payload);
            $response = $this->callProvider($endpoint, [], 'POST');


            $queryString = http_build_query($payload);
            $endpoint = '/bitvcard/getcard_withdrawstatus/?' . $queryString;

            return $this->callProvider($endpoint, [], 'GET');

        } catch (\Exception $e) {
            VirtualLogger::error('Error checking withdrawal status', [
                'reference' => $reference,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'Failed to check withdrawal status'
            ];
        }
    }

    public function getStrowalletMode(): ?string
    {
        return config('services.strollwallet.mode') === 'sandbox' ? 'sandbox' : null;
    }

}
