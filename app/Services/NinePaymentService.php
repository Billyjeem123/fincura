<?php

namespace App\Services;

use App\Exceptions\APIException;
use App\Helpers\AccountManagerLogger;
use App\Helpers\KycLogger;
use App\Helpers\PaymentLogger;
use App\Models\User;
use App\Models\VirtualAccount;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class NinePaymentService
{
    private $baseUrl;
    private $username;
    private $password;
    private $clientId;
    private $clientSecret;

    protected ImageUrlConverter $imageConverter;

    public function __construct()
    {
        $this->baseUrl = config('services.nine_psb.base_url');
        $this->username = config('services.nine_psb.username');
        $this->password = config('services.nine_psb.password');
        $this->clientId = config('services.nine_psb.client_id');
        $this->clientSecret = config('services.nine_psb.client_secret');
        $this->imageConverter = new ImageUrlConverter();
    }

    /**
     * Get access token from 9PSB API
     *
     * @return array|null
     */
    public function getAccessToken(): ?array
    {
        try {
            $cachedToken = Cache::get('nine_psb_access_token');

            if ($cachedToken && isset($cachedToken['expires_at'])) {
                $expiresAt = Carbon::parse($cachedToken['expires_at']);

                if ($expiresAt->isFuture()) {
                    return $cachedToken;
                }

                 # Token expired - attempt to refresh
                if (isset($cachedToken['refresh_token'])) {
                    $refreshedToken = $this->refreshAccessToken($cachedToken['refresh_token']);
                    if ($refreshedToken && isset($refreshedToken['access_token'])) {
                        return $refreshedToken;
                    }

                    PaymentLogger::warning('9PSB token expired and refresh failed, will request new one.');
                }
            }

            $payload = [
                'username' => $this->username,
                'password' => $this->password,
                'clientId' => $this->clientId,
                'clientSecret' => $this->clientSecret,
            ];



             # Fetch new token
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->post($this->baseUrl . '/waas/api/v1/authenticate', $payload);

            if ($response->successful()) {
                $body = $response->json();

                $tokenData = [
                    'access_token' => $body['accessToken'],
                    'refresh_token' => $body['refreshToken'] ?? null,
                    'expires_in' => $body['expiresIn'],
                    'expires_at' => now()->addSeconds($body['expiresIn']),
                ];

                 # Cache for the duration minus 5 minutes as buffer
                $cacheExpiry = ($body['expiresIn'] / 60) - 5;
                Cache::put('nine_psb_access_token', $tokenData, $cacheExpiry);

                return $tokenData;
            } else {
                PaymentLogger::error('Failed to obtain 9PSB access token', [
                    'status' => $response->status(),
                    'response' => $response->body()
                ]);
                return null;
            }
        } catch (\Exception $e) {
            PaymentLogger::error('Exception while obtaining 9PSB access token', [
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Refresh access token using refresh token
     *
     * @param string $refreshToken
     * @return array|null
     */
    private function refreshAccessToken(string $refreshToken): ?array
    {
        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->post($this->baseUrl . '/waas/api/v1/refresh', [
                'refresh_token' => $refreshToken,
            ]);

            if ($response->successful()) {
                $body = $response->json();

                $tokenData = [
                    'access_token' => $body['accessToken'],
                    'refresh_token' => $body['refreshToken'] ?? $refreshToken,
                    'expires_in' => $body['expiresIn'],
                    'expires_at' => now()->addSeconds($body['expiresIn']),
                ];

                $cacheExpiry = ($body['expiresIn'] / 60) - 5;
                Cache::put('nine_psb_access_token', $tokenData, $cacheExpiry);

                return $tokenData;
            }

            return null;
        } catch (\Exception $e) {
            PaymentLogger::error('Exception while refreshing 9PSB token', [
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Make authenticated request to 9PSB API
     *
     * @param string $method
     * @param string $endpoint
     * @param array $data
     * @return \Illuminate\Http\Client\Response|null
     */
    public function makeAuthenticatedRequest($method, $endpoint, $data = [])
    {
        $tokenData = $this->getAccessToken();
        if (!is_array($tokenData) || !isset($tokenData['access_token'])) {
            PaymentLogger::warning('9PSB access token retrieval failed', [
                'tokenData' => $tokenData
            ]);
            return null;
        }

        $method = strtolower($method);
        try {

            $response = Http::timeout(30)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $tokenData['access_token'],
                ])
                ->{$method}($this->baseUrl . $endpoint, $data);
            if (!$response->successful()) {
                PaymentLogger::warning('9PSB API unsuccessful response', [
                    'endpoint' => $endpoint,
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);
            }

            return $response;

        } catch (\Exception $e) {
            PaymentLogger::error('Exception during 9PSB authenticated request', [
                'method' => $method,
                'endpoint' => $endpoint,
                'message' => $e->getMessage()
            ]);

            return null;
        }
    }

    /**
     * Format user data for 9PSB wallet creation
     *
     * @param array $validatedData
     * @return array
     */
    private function formatNinePsbWalletData(array $validatedData): array
    {

        return [
            'transaction_tracking_ref' => 'TXN-' . strtoupper(uniqid()) . '-' . time(),
            'last_name' => $validatedData['last_name'],
            'other_names' => $validatedData['first_name'],
            'phone_no' => $validatedData['phone_number'],
            'gender' => $this->mapGender($validatedData['gender'] ?? 'male'),
            'date_of_birth' => $this->formatDateOfBirth($validatedData['date_of_birth'] ?? null),
            'address' => $validatedData['address'] ?? 'Lagos Nigeria',
            'email' => $validatedData['email'],
            'bvn' => "22547614959",
            'nin' => $validatedData['nin'] ?? null,
            'nin_user_id' => $validatedData['nin_user_id'] ?? null,
        ];
    }

    /**
     * Create wallet account on 9PSB
     *
     * @param array $data
     * @param $user
     * @return array
     */

    public function createWalletAccount001(array $data, $user): array
    {
        try {
            // 1. We skip the real API request for this sync process
            /*
            $response = $this->makeAuthenticatedRequest('POST', '/waas/api/v1/open_wallet', $requestData);
            $responseData = $response?->json() ?? null;
            */

            // 2. Use your static data for the sync/migration
            // Note: I restructured this to match what your saveVirtualAccount expects
            $responseData = [
                'status' => 'SUCCESS', // Set this so it passes the check below
                'transactionTrackingRef' =>  'SYNC_' . uniqid(),
                'data' => [
                    'tier' => 1,
                    'status' => 'ACTIVE',
                    'accountBalance' => 0,
                    'phoneNumber' => $data['phone_no'] ?? null,
                    'orderRef' => '1101255247',
                    'fullName' => $data['last_name'] . ' ' . $data['other_names'],
                    'accountNumber' => '1101255247', // The 9PSB account number
                    'customerID' => '125524',
                    'bvn' => $data['bvn'] ?? null
                ],
            ];

            // 3. Trigger the saving and the Event
            if ($responseData['status'] === 'SUCCESS') {

                // This calls the method that creates the VirtualAccount record
                // and dispatches InitialBalanceTransferTriggered
                $this->saveVirtualAccount($responseData, $user);

                return [
                    'success' => true,
                    'message' => 'Wallet account synced and migration triggered successfully',
                    'data' => $responseData['data'],
                ];
            }

            return [
                'success' => false,
                'message' => 'Sync failed',
                'data' => null,
            ];

        } catch (\Exception $e) {
            AccountManagerLogger::error('Exception while syncing 9PSB wallet', [
                'message' => $e->getMessage(),
                'user_id' => $user->id
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ];
        }
    }
    public function createWalletAccount(array $data, $user): array
    {
        try {
            $requestData = [
                'transactionTrackingRef' => $data['transaction_tracking_ref'],
                'lastName' => $data['last_name'],
                'otherNames' => $data['other_names'],
                'phoneNo' => $data['phone_no'],
                'gender' => match(strtolower($data['gender'] ?? '')) {
                    'female' => '0',
                    'male'   => '1',
                    default  => 1,
                },
                'dateOfBirth' => $this->normalizeDateFor9PSB($data['date_of_birth']),
                'address' => "Lagos Nigeria",
                'email' => $data['email'],
                'bvn' => $data['bvn'] ?? null,
            ];

            if (!empty($data['bvn'])) {
                $requestData['bvn'] = $data['bvn'];
            } elseif (!empty($data['nin']) && !empty($data['nin_user_id'])) {
                $requestData['nationalIdentityNo'] = $data['nin'];
                $requestData['ninUserId'] = $data['nin_user_id'];
            } else {
                return [
                    'success' => false,
                    'message' => 'Either BVN or NIN with NIN User ID is required',
                    'data'    => null,
                ];
            }

            $response = $this->makeAuthenticatedRequest('POST', '/waas/api/v1/open_wallet', $requestData);
            AccountManagerLogger::log("data returned", ['data' => $response]);

            $responseData = $response?->json() ?? null;

            if (isset($responseData['status']) && $responseData['status'] === 'SUCCESS') {
                $this->saveVirtualAccount($responseData, $user);

                return [
                    'success' => true,
                    'message' => 'Wallet account created successfully',
                    'data' => $responseData['data'] ?? null,
                ];
            }

            $errorData = $responseData ?? ['message' => 'No response received'];

            AccountManagerLogger::error('Failed to create 9PSB wallet', [
                'user_id' => $user->id,
                'error' => $errorData
            ]);

            return [
                'success' => false,
                'message' => $errorData['message'] ?? 'Wallet creation failed',
                'data' => $errorData['data'] ?? null,
            ];

        } catch (\Exception $e) {
            AccountManagerLogger::error('Exception while creating 9PSB wallet', [
                'message' => $e->getMessage(),
                'user_id' => $user->id
            ]);

            return [
                'success' => false,
                'message' => 'Wallet creation failed due to system error',
                'data' => null,
            ];
        }
    }



    /**
     * Normalize date string for 9PSB wallet API.
     *
     * Converts any valid Y-m-d or Y/m/d date to d/m/Y format.
     * Returns null if input is invalid or empty.
     *
     * @param string|null $date
     * @return string|null
     */
    private function normalizeDateFor9PSB(?string $date): ?string
    {
        if (empty($date)) {
            return null;
        }

        try {
            $dt = new \DateTime($date);
            return $dt->format('d/m/Y');  # 21/12/2001
        } catch (\Exception $e) {
             # Optional: log the error for debugging
            AccountManagerLogger::warning('Failed to normalize date for 9PSB', ['input' => $date]);
            return null;
        }
    }


    /**
     * Save 9PSB wallet to database
     *
     * @param array $data
     * @param $user
     * @return void
     */
    public function saveVirtualAccount(array $data, $user): void
    {
        try {
            $walletData = $data['data'] ?? null;

            if (!$walletData) {
                AccountManagerLogger::error('Missing 9PSB wallet data in response.');
                return;
            }
            $virtualAccount = VirtualAccount::create([
                'user_id' => $user->id,
                'wallet_id' => User::getWalletIdByUserId($user->id),
                'account_number' => $walletData['accountNumber'] ?? null,
                'bank_name' => '9 Payment Service Bank',  # Static bank name for 9PSB
                'account_name' => $walletData['fullName'],
                'provider' => '9psb',
                'account_ref' => $data['transactionTrackingRef'] ?? null,
                'account_holder_id' => $walletData['accountNumber'] ?? null,  # Use account number as holder ID
                'bvn' => $walletData['bvn'] ?? null,
                'raw_response' => [
                    'tier' => $walletData['tier'] ?? 1,
                    'status' => $walletData['status'] ?? 'ACTIVE',
                    'balance' => $walletData['accountBalance'] ?? 0.00,
                    'phone_number' => $walletData['phoneNumber'] ?? null,
                    'full_response' => $walletData
                ]
            ]);

           $userData = $user->load('virtual_accounts');
           $userAccount = $user->virtual_accounts->first();

           event(new \App\Events\InitialBalanceTransferTriggered($userData, $userAccount));

            AccountManagerLogger::log('9PSB wallet saved successfully for user ID ' . $user->id);

        } catch (\Exception $e) {
            AccountManagerLogger::error('Failed to save 9PSB wallet: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'data' => $data
            ]);
        }
    }

    /**
     * Get wallet enquiry
     *
     * @param string $accountNumber
     * @return array|null
     */
    public function getWalletEnquiry(string $accountNumber): ?array
    {
        try {
            $response = $this->makeAuthenticatedRequest('POST', '/waas/api/v1/wallet_enquiry', [
                'accountNo' => $accountNumber
            ]);

            if ($response && $response->successful()) {
                return $response->json();
            }

            return null;
        } catch (\Exception $e) {
            PaymentLogger::error('Exception while fetching wallet enquiry', [
                'account_number' => $accountNumber,
                'message' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Map gender to 9PSB format
     *
     * @param string $gender
     * @return int
     */
    private function mapGender(string $gender): int
    {
        return strtolower($gender) === 'female' ? 1 : 0;
    }

    /**
     * Format date of birth to 9PSB format (dd/MM/yyyy)
     *
     * @param string|null $dateOfBirth
     * @return string
     */
    private function formatDateOfBirth(?string $dateOfBirth): string
    {
        if (!$dateOfBirth) {
            return now()->subYears(25)->format('d/m/Y');  # Default to 25 years ago
        }

        try {
            return Carbon::parse($dateOfBirth)->format('d/m/Y');
        } catch (\Exception $e) {
            return now()->subYears(25)->format('d/m/Y');
        }
    }




    public function getBanksList(): array
    {
        try {
            $response = $this->makeAuthenticatedRequest('POST', '/waas/api/v1/get_banks', []);
            if ($response && $response->successful()) {
                return [
                    'success' => true,
                    'message' => 'Banks fetched successfully',
                    'data' => $response->json()['data'] ?? []
                ];
            }
            return [
                'success' => false,
                'message' => 'Unable to fetch banks list',
                'error' => $response ? $response->json() : null
            ];
        } catch (\Exception $e) {
            PaymentLogger::error('9PSB get_banks failed', [
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while fetching banks',
                'error' => $e->getMessage()
            ];
        }
    }



    public function verifyBankAccount(array $data): array
    {
        try {
            $payload = [
                'customer' => [
                    'account' => [
                        'number' => $data['account_number'],
                        'bank' => $data['bank_code']
                    ]
                ]
            ];

            $response = $this->makeAuthenticatedRequest(
                'POST',
                '/waas/api/v1/other_banks_enquiry',
                $payload
            );

            if ($response && $response->successful()) {
                $responseData = $response->json();

                return [
                    'success' => true,
                    'message' => 'Account resolved successfully',
                    'data' => $responseData
                ];
            }

            return [
                'success' => false,
                'message' => 'Unable to resolve account details',
                'error' => $response ? $response->json() : null
            ];

        } catch (\Exception $e) {
            PaymentLogger::error('9PSB account verification failed', [
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while resolving account',
                'error' => $e->getMessage()
            ];
        }
    }

    public function upgradeWalletToTier2Account(array $data): array
    {
        try {
            KycLogger::log("Starting 9PSB Tier 2 Upgrade Process", ['user_id' => $data['user_id'] ?? 'unknown']);

            $tokenData = $this->getAccessToken();
            if (!isset($tokenData['access_token'])) {
                throw new \Exception("Failed to retrieve 9PSB Access Token.");
            }

            $url = $this->baseUrl . '/waas/api/v1/wallet_upgrade_file_upload';
            $request = Http::withToken($tokenData['access_token'])->asMultipart();

             # --- STEP 1: ATTACH STRING FIELDS ---
            $skipKeys = ['file_fields'];
            foreach ($data as $key => $value) {
                if (in_array($key, $skipKeys) || is_array($value)) {
                    continue;
                }

                 # 9PSB requires non-null values for all required string fields.
                 # If the key exists but is null, we pass an empty string to avoid "Missing Key" errors.
                $stringValue = (string)($value ?? '');
                $request->attach($key, $stringValue);

                KycLogger::log("String field attached: {$key}", ['length' => strlen($stringValue)]);
            }

             # --- STEP 2: ATTACH FILE FIELDS ---
            if (!empty($data['file_fields']) && is_array($data['file_fields'])) {
                foreach ($data['file_fields'] as $fieldName => $fileValue) {

                    if (empty($fileValue)) {
                        KycLogger::log("Skipping empty file field: {$fieldName}");
                        continue;
                    }

                    if (filter_var($fileValue, FILTER_VALIDATE_URL)) {
                         # PROCESS REMOTE URL
                        $result = $this->imageConverter->compressAndGetContent(
                            $fileValue,
                            $fieldName,
                            140  # 9PSB Hard Limit is 150kb
                        );

                         # VALIDATION: This is where 'contents' key error usually originates.
                         # If $result['content'] is empty, Http::attach() will throw the exception.
                        if (!isset($result['content']) || empty($result['content'])) {
                            $errorMsg = "CONTENT MISSING: Param '{$fieldName}' returned empty from ImageConverter.";
                            KycLogger::log($errorMsg, [
                                'source_url' => $fileValue,
                                'result_keys_received' => array_keys($result)
                            ]);
                            throw new \Exception($errorMsg);
                        }

                        $content = $result['content'];
                        $filename = $result['filename'] ?? "{$fieldName}.jpg";

                         # Attach to multipart request
                        $request->attach($fieldName, $content, $filename);

                        KycLogger::log("File successfully attached from URL: {$fieldName}", [
                            'filename' => $filename,
                            'size_kb'  => $result['size_kb'] ?? 'unknown'
                        ]);

                    } else if (file_exists($fileValue)) {
                         # PROCESS LOCAL PATH
                        $fileContent = fopen($fileValue, 'r');

                        if (!$fileContent) {
                            throw new \Exception("Could not open local file stream for field: {$fieldName} at path: {$fileValue}");
                        }

                        $filename = basename($fileValue) ?: "{$fieldName}.jpg";
                        $request->attach($fieldName, $fileContent, $filename);

                        KycLogger::log("File successfully attached from Local Path: {$fieldName}", ['path' => $fileValue]);
                    } else {
                        KycLogger::log("Warning: File field '{$fieldName}' provided but file not found or invalid URL.", ['value' => $fileValue]);
                    }
                }
            }

             # --- STEP 3: EXECUTE REQUEST ---
            KycLogger::log("Sending POST request to 9PSB", ['url' => $url]);

            $response = $request->post($url);

            KycLogger::log("9PSB upgrade response received", [
                'status' => $response?->status(),
                'body'   => $response?->json(),
            ]);

            if ($response && $response->successful()) {
                return [
                    'success' => true,
                    'data'    => $response->json()
                ];
            }

            return [
                'success' => false,
                'message' => 'API Error from 9PSB',
                'status'  => $response?->status(),
                'error'   => $response?->json() ?? 'No response body',
            ];

        } catch (\Exception $e) {
             # This catch block now captures the specific field name if it fails during the loop
            KycLogger::log("CRITICAL EXCEPTION in upgradeWalletToTier2Account", [
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error'   => $e->getMessage()
            ];
        }
    }


    public function upgradeWalletToTier3Account(array $data): array
    {
        try {
            KycLogger::log("Starting 9PSB Tier 3 Upgrade Process", ['user_id' => $data['user_id'] ?? 'unknown']);

            $tokenData = $this->getAccessToken();
            if (!isset($tokenData['access_token'])) {
                throw new \Exception("Failed to retrieve 9PSB Access Token.");
            }

            $url = $this->baseUrl . '/waas/api/v1/walletUpgrade-tier3-multipart';
            $request = Http::withToken($tokenData['access_token'])->asMultipart();

            # --- STEP 1: ATTACH STRING FIELDS ---
            $skipKeys = ['file_fields'];
            foreach ($data as $key => $value) {
                if (in_array($key, $skipKeys) || is_array($value)) {
                    continue;
                }

                # 9PSB requires non-null values for all required string fields.
                # If the key exists but is null, we pass an empty string to avoid "Missing Key" errors.
                $stringValue = (string)($value ?? '');
                $request->attach($key, $stringValue);

                KycLogger::log("String field attached: {$key}", ['length' => strlen($stringValue)]);
            }

            # --- STEP 2: ATTACH FILE FIELDS ---
            if (!empty($data['file_fields']) && is_array($data['file_fields'])) {
                foreach ($data['file_fields'] as $fieldName => $fileValue) {

                    if (empty($fileValue)) {
                        KycLogger::log("Skipping empty file field: {$fieldName}");
                        continue;
                    }

                    if (filter_var($fileValue, FILTER_VALIDATE_URL)) {
                        # PROCESS REMOTE URL
                        $result = $this->imageConverter->compressAndGetContent(
                            $fileValue,
                            $fieldName,
                            140  # 9PSB Hard Limit is 150kb
                        );

                        # VALIDATION: This is where 'contents' key error usually originates.
                        # If $result['content'] is empty, Http::attach() will throw the exception.
                        if (!isset($result['content']) || empty($result['content'])) {
                            $errorMsg = "CONTENT MISSING: Param '{$fieldName}' returned empty from ImageConverter.";
                            KycLogger::log($errorMsg, [
                                'source_url' => $fileValue,
                                'result_keys_received' => array_keys($result)
                            ]);
                            throw new \Exception($errorMsg);
                        }

                        $content = $result['content'];
                        $filename = $result['filename'] ?? "{$fieldName}.jpg";

                        # Attach to multipart request
                        $request->attach($fieldName, $content, $filename);

                        KycLogger::log("File successfully attached from URL: {$fieldName}", [
                            'filename' => $filename,
                            'size_kb'  => $result['size_kb'] ?? 'unknown'
                        ]);

                    } else if (file_exists($fileValue)) {
                        # PROCESS LOCAL PATH
                        $fileContent = fopen($fileValue, 'r');

                        if (!$fileContent) {
                            throw new \Exception("Could not open local file stream for field: {$fieldName} at path: {$fileValue}");
                        }

                        $filename = basename($fileValue) ?: "{$fieldName}.jpg";
                        $request->attach($fieldName, $fileContent, $filename);

                        KycLogger::log("File successfully attached from Local Path: {$fieldName}", ['path' => $fileValue]);
                    } else {
                        KycLogger::log("Warning: File field '{$fieldName}' provided but file not found or invalid URL.", ['value' => $fileValue]);
                    }
                }
            }

            # --- STEP 3: EXECUTE REQUEST ---
            KycLogger::log("Sending POST request to 9PSB", ['url' => $url]);

            $response = $request->post($url);

            KycLogger::log("9PSB upgrade response received", [
                'status' => $response?->status(),
                'body'   => $response?->json(),
            ]);

            if ($response && $response->successful()) {
                return [
                    'success' => true,
                    'data'    => $response->json()
                ];
            }

            return [
                'success' => false,
                'message' => 'API Error from 9PSB',
                'status'  => $response?->status(),
                'error'   => $response?->json() ?? 'No response body',
            ];

        } catch (\Exception $e) {
            # This catch block now captures the specific field name if it fails during the loop
            KycLogger::log("CRITICAL EXCEPTION in upgradeWalletToTier3Account", [
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error'   => $e->getMessage()
            ];
        }
    }










    /**
     * Check the status of a wallet upgrade request
     *
     * @param string $accountNumber Customer wallet account number
     * @return array
     */
    public function checkUpgradeStatus(string $accountNumber): array
    {
        try {
            $payload = [
                'accountNumber' => $accountNumber
            ];
            $response = $this->makeAuthenticatedRequest(
                'POST',
                '/waas/api/v1/upgrade_status',
                $payload
            );

            if ($response && $response->successful()) {
                $responseData = $response->json();

                return [
                    'success' => true,
                    'status' => $responseData['data']['status'] ?? null,
                    'message' => $responseData['data']['message'] ?? $responseData['message'] ?? null,
                    'data' => $responseData
                ];
            }

            return [
                'success' => false,
                'message' => 'Unable to fetch upgrade status',
                'error' => $response ? $response->json() : null
            ];

        } catch (\Exception $e) {
            AccountManagerLogger::error('9PSB upgrade status check failed', [
                'account_number' => $accountNumber,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'An error occurred while checking upgrade status',
                'error' => $e->getMessage()
            ];
        }
    }

    public function fundWallet($walletNumber, $amount, $transactionId)
    {
        $payload = [
            "accountNo" => $walletNumber,
            "totalAmount" => $amount,
            "transactionId" => $transactionId,
            "narration" => "oooo",
            "merchant" => [
                "isFee" => false,
                "merchantFeeAccount"=> "",
                "merchantFeeAmount" => ""
            ]
        ];

        $response = $this->makeAuthenticatedRequest(
            'POST',
            '/waas/api/v1/credit/transfer',
            $payload
        );

        if (!$response) {
            return [
                'success' => false,
                'message' => 'No response from API'
            ];
        }

        return [
            'success' => $response->successful(),
            'data' => $response->json(),
            'status' => $response->status()
        ];
    }


}
