<?php

namespace App\Services;

use App\Helpers\FlightLogger;
use App\Helpers\Utility;
use App\Http\Middleware\Authenticate;
use App\Jobs\ProcessSafeHavenFlightRevenueSweepJob;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class FlightService
{
    protected string $baseUrl;
    protected string $username;
    protected string $password;
    protected ?string $token = null;

    public function __construct()
    {
        $this->baseUrl  = config('services.wakanow.base_url');
        $this->username = config('services.wakanow.username');
        $this->password = config('services.wakanow.password');
    }

    public function authenticate(): array
    {
        try {
            $response = Http::asForm()
                ->timeout(30)
                ->post($this->baseUrl . '/token', [
                    'grant_type' => 'password',
                    'username'   => $this->username,
                    'password'   => $this->password,
                ]);

            if ($response->successful()) {
                $data = $response->json();

                $accessToken = $data['access_token'] ?? null;
                $expiresIn   = $data['expires_in'] ?? 3500;

                if ($accessToken) {
                    Cache::put('wakanow_access_token', $accessToken, $expiresIn - 60);
                }

                return [
                    'success' => true,
                    'message' => 'Authentication successful',
                    'data'    => $data,
                ];
            }

            $errorData = $response->json();
            FlightLogger::error("Wakanow authentication failed", [
                'status_code' => $response->status(),
                'response' => $errorData
            ]);

            return [
                'success' => false,
                'message' => $errorData['error_description'] ?? 'Authentication failed',
                'data'    => $errorData,
            ];

        } catch (Exception $e) {
            FlightLogger::error("Wakanow Auth error: {$e->getMessage()}");
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'data'    => [],
            ];
        }
    }

    /**
     * Always use cached token if valid
     */
    private function withAuth()
    {
        $token = Cache::get('wakanow_access_token');

        if (!$token) {
            $auth = $this->authenticate();
            if (!$auth['success']) {
                throw new Exception("Failed to authenticate: " . $auth['message']);
            }
            $token = $auth['data']['access_token'] ?? null;
        }

        return Http::withToken($token)
            ->acceptJson()
            ->timeout(60)
            ->withHeaders([
                'Accept-Encoding' => 'gzip, deflate',
                'Content-Type' => 'application/json'
            ]);
    }


    /**
     * Enhanced service method with better error handling
     */
    public function searchFlights(array $payload): array
    {
        $endpoint = '/api/flight/search';

        try {
            return $this->request('post', $endpoint, $payload);

        } catch (\Exception $e) {
            throw $e;
        }
    }


    /**
     * Flight Select (get price details using SelectData from search)
     */
    public function selectFlight(array $params): array
    {
        if (empty($params['selectData'])) {
            return $this->errorResponse("Missing required field: selectData");
        }

        return $this->request('post', '/api/flight/select', $params);
    }


    /**
     * Process Flight Booking
     */
    public function bookFlight(array $validated): array
    {
        $endpoint = '/api/flight/book';

        $payload = [
            'PassengerDetails'   => $validated['PassengerDetails'],
            'BookingItemModels'  => $validated['BookingItemModels'],
            'BookingId'          => $validated['BookingId'],
        ];

        try {
            $response = $this->request('post', $endpoint, $payload);

            FlightLogger::log("Wakanow Flight Book Response", [
                'success' => $response['success'] ?? false,
                'booking_id' => $payload['BookingId']
            ]);

            return $response;

        } catch (\Exception $e) {
            FlightLogger::error("Flight booking error", [
                'error' => $e->getMessage(),
                'booking_id' => $payload['BookingId'] ?? null
            ]);
            throw $e;
        }
    }


    /**
     * Ticket Flight (issue ticket after booking & payment)
     */
    public function ticketFlight(string $bookingId, string $pnrNumber): array
    {
        $endpoint = '/api/flight/ticketpnr';

        $payload = [
            'BookingId' => $bookingId,
            'PnrNumber' => $pnrNumber,
        ];


        try {
            $response = $this->request('post', $endpoint, $payload);

            FlightLogger::log("Wakanow Flight Ticket Response", [
                'booking_id' => $bookingId,
                'pnr_number' => $pnrNumber,
                'success'    => $response['success'] ?? false,
                'message'    => $response['message'] ?? '',
            ]);

            return $response;

        } catch (\Exception $e) {
            FlightLogger::error("Wakanow Flight Ticket API Error", [
                'error' => $e->getMessage(),
                'booking_id' => $bookingId,
                'pnr_number' => $pnrNumber,
            ]);

            throw $e;
        }
    }


    /**
     * Static Data - Airports
     */
    public function getAirports(): array
    {
        try {
            $http = $this->withAuth();
            $endpoint = '/api/flight/airports';
            $url = rtrim($this->baseUrl, '/') . $endpoint;

            $response = $http->get($url);
            return [
                'success' => $response->successful(),
                'status_code' => $response->status(),
                'headers' => $response->headers(),
                'raw_body' => $response->body(),
                'response_object' => $response
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'status_code' => 500,
                'headers' => [],
                'raw_body' => null,
                'response_object' => null
            ];
        }
    }


    /**
     * Wallet Balance
     */
    public function walletBalance(): array
    {
        return $this->request('get', '/api/payment/walletbalance');
    }

    /**
     * Generic request handler with improved error handling and logging
     */
    private function request(string $method, string $endpoint, array $payload = []): array
    {
        $startedAt = microtime(true);

        try {
            $http = $this->withAuth();
            $url = rtrim($this->baseUrl, '/') . $endpoint;

            $response = $method === 'post'
                ? $http->post($url, $payload)
                : $http->get($url, $payload);

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            FlightLogger::log("Wakanow API Response", [
                'method'      => strtoupper($method),
                'endpoint'    => $endpoint,
                'status_code' => $response->status(),
                'duration_ms' => $durationMs,
            ]);

            if ($response->successful()) {
                $data = $this->parseResponse($response);
                return $this->formatResponse($data, $response->status());
            }

            if ($response->status() === 401) {
                Cache::forget('wakanow_access_token');
                FlightLogger::error("Wakanow authentication failed, token cache cleared", [
                    'endpoint'    => $endpoint,
                    'status_code' => 401,
                ]);
            }

            $errorData = $this->parseResponse($response);
            $errorMsg = is_array($errorData)
                ? (string) ($errorData['Message'] ?? $errorData['message'] ?? 'Request failed')
                : 'Request failed';

            FlightLogger::error("Wakanow API Error", [
                'endpoint'      => $endpoint,
                'status_code'   => $response->status(),
                'error_message' => $errorMsg,
            ]);

            return [
                'success'     => false,
                'ambiguous'   => $response->status() >= 500 || in_array($response->status(), [408, 425, 429], true),
                'message'     => $errorMsg,
                'data'        => $errorData,
                'status_code' => $response->status(),
            ];

        } catch (ConnectionException $e) {
            FlightLogger::error("Wakanow API ConnectionException", [
                'endpoint' => $endpoint,
                'error'    => $e->getMessage(),
            ]);
            return array_merge($this->errorResponse("The request timed out, please verify booking status before retrying", 408), [
                'ambiguous' => true,
            ]);
        } catch (RequestException $e) {
            FlightLogger::error("Wakanow API RequestException", [
                'endpoint' => $endpoint,
                'error'    => $e->getMessage(),
            ]);
            return array_merge($this->errorResponse("The flight provider is currently unavailable", 503), [
                'ambiguous' => true,
            ]);
        } catch (Exception $e) {
            FlightLogger::error("Wakanow API unexpected exception", [
                'endpoint' => $endpoint,
                'error'    => $e->getMessage(),
            ]);
            return array_merge($this->errorResponse($e->getMessage(), 500), [
                'ambiguous' => true,
            ]);
        }
    }

    /**
     * Normalize responses
     */
    private function formatResponse($response, int $statusCode = 200): array
    {
        if (is_array($response) && isset($response[0]) && is_array($response[0]) && isset($response[0]['AirportCode'])) {
            return [
                'success' => true,
                'message' => 'Airports fetched successfully',
                'data'    => $response,
                'status_code' => $statusCode
            ];
        }

        if (isset($response['FlightCombination']) || isset($response['Results'])) {
            return [
                'success' => true,
                'message' => 'Flight search completed successfully',
                'data'    => $response,
                'status_code' => $statusCode
            ];
        }

        if (isset($response['BookingId'])) {
            return [
                'success' => true,
                'message' => 'Flight booked successfully',
                'data'    => $response,
                'status_code' => $statusCode
            ];
        }

        if (isset($response['access_token'])) {
            return [
                'success' => true,
                'message' => 'Authentication successful',
                'data'    => $response,
                'status_code' => $statusCode
            ];
        }

        if (isset($response['status']) && $response['status'] === false) {
            return [
                'success' => false,
                'message' => $response['message'] ?? 'Request failed',
                'data'    => $response['data'] ?? $response,
                'status_code' => $response['status_code'] ?? $statusCode
            ];
        }

        $success = !isset($response['error']) && !isset($response['parse_error']);

        return [
            'success' => $success,
            'message' => $response['message'] ?? ($success ? 'Request successful' : 'Request failed'),
            'data'    => $response,
            'status_code' => $statusCode
        ];
    }

    private function errorResponse(string $errorMessage, int $statusCode = 500): array
    {
        return [
            'success' => false,
            'message' => $errorMessage,
            'data'    => [],
            'status_code' => $statusCode
        ];
    }


    /**
     * Parse response handling compressed/encoded data
     */
    private function parseResponse($response): array
    {
        $body = $response->body();

        $json = $response->json();
        if (is_array($json)) {
            return $json;
        }

        $json = json_decode($body, true);
        if (is_array($json)) {
            return $json;
        }

        FlightLogger::error("Failed to parse Wakanow response", [
            'body_sample' => substr($body, 0, 200),
            'length'      => strlen($body)
        ]);

        return [
            'raw_response' => $body,
            'parse_error'  => 'Could not parse response (Base64+Gzip expected)',
        ];
    }

    /**
     * Compute a canonical SHA-256 fingerprint for flight payment idempotency validation.
     */
    public function computePaymentFingerprint(
        int $userId,
        string $bookingId,
        string $pnrNumber,
        string $amount,
        string $currency = 'NGN'
    ): string {
        $canonical = implode('|', [
            (string) $userId,
            trim($bookingId),
            strtoupper(trim($pnrNumber)),
            bcadd($amount, '0', 2),
            strtoupper(trim($currency)),
        ]);

        return hash('sha256', $canonical);
    }

    /**
     * Debit wallet and create transaction log (called atomically before provider ticketing)
     */
    public function debitWalletAndCreateLog(
        int $userId,
        float $amount,
        float $charges,
        float $totalAmount,
        string $bookingId,
        string $transactionType = 'flight_payment_pending',
        ?string $idempotencyKey = null
    ): array {
        $result = Utility::executeWithWalletLock(function () use ($userId, $amount, $charges, $totalAmount, $bookingId, $transactionType, $idempotencyKey) {
            return DB::transaction(function () use ($userId, $amount, $charges, $totalAmount, $bookingId, $transactionType, $idempotencyKey) {

                if ($idempotencyKey) {
                    $existingTransaction = TransactionLog::where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existingTransaction) {
                        FlightLogger::log("Duplicate detected inside wallet lock", [
                            'idempotency_key' => $idempotencyKey,
                            'user_id' => $userId,
                        ]);

                        return [
                            'success' => true,
                            'message' => 'Transaction already processed (idempotent)',
                            'data' => [
                                'new_balance' => $existingTransaction->amount_after,
                                'amount' => $totalAmount,
                                'duplicate' => true,
                                'transaction_id' => $existingTransaction->id,
                                'transaction' => $existingTransaction,
                            ]
                        ];
                    }
                }

                $wallet = Wallet::where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();

                if (!$wallet) {
                    return [
                        'success' => false,
                        'message' => 'Wallet not found for user',
                    ];
                }

                $totalStr = bcadd((string) $totalAmount, '0', 2);
                $beforeStr = bcadd((string) $wallet->amount, '0', 2);

                if (bccomp($beforeStr, $totalStr, 2) < 0) {
                    return [
                        'success' => false,
                        'message' => 'Insufficient wallet balance',
                        'data' => [
                            'current_balance' => $beforeStr,
                            'required' => $totalStr,
                        ]
                    ];
                }

                $walletBalanceBefore = $beforeStr;
                $wallet->amount = bcsub($beforeStr, $totalStr, 2);
                $wallet->save();

                $isPendingType = in_array($transactionType, ['flight_payment_pending', 'flight_ticketing_pending'], true);

                $transaction = TransactionLog::create_transaction([
                    'user_id' => $userId,
                    'service_type' => 'flight_payment',
                    'category' => 'flight_payment',
                    'transaction_reference' => $bookingId,
                    'amount' => $amount,
                    'charges' => $charges,
                    'amount_before' => $walletBalanceBefore,
                    'amount_after' => $wallet->amount,
                    'status' => $isPendingType ? 'pending' : 'success',
                    'fee_sweep_status' => 'pending',
                    'wallet_id' => $wallet->id,
                    'provider' => 'wallet',
                    'currency' => 'NGN',
                    'type' => 'debit',
                    'description' => "Flight ticket payment for Booking Number $bookingId",
                    'idempotency_key' => $idempotencyKey,
                ]);

                FlightLogger::log("Wallet debited and transaction created", [
                    'user_id' => $userId,
                    'base_amount' => $amount,
                    'charges' => $charges,
                    'total_amount' => $totalAmount,
                    'reference' => $bookingId,
                    'new_balance' => $wallet->amount,
                    'transaction_created' => (bool) $transaction,
                    'transaction_type' => $transactionType,
                    'idempotency_key' => $idempotencyKey,
                ]);

                return [
                    'success' => true,
                    'message' => 'Wallet debited and transaction logged',
                    'data' => [
                        'new_balance' => $wallet->amount,
                        'amount' => $totalAmount,
                        'duplicate' => false,
                        'transaction' => $transaction['transaction'],
                    ]
                ];
            });
        }, 'flight_debit', $idempotencyKey ?? $bookingId);

        return Utility::normalizeWalletResult($result ?? [
            'success' => false,
            'status' => false,
            'message' => 'Wallet operation failed',
            'data' => [],
        ]);
    }


    /**
     * Revert a wallet debit and update the transaction log.
     */
    public function revertWalletDebit(int $userId, float $amount, string $reference, string $reason): array
    {
        return DB::transaction(function () use ($userId, $amount, $reference, $reason) {
            $wallet = Wallet::where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if (!$wallet) {
                return [
                    'success' => false,
                    'message' => 'Wallet not found for user to revert debit',
                ];
            }

            $walletBalanceBefore = $wallet->amount;
            $wallet->increment('amount', $amount);
            $wallet->refresh();

            $transactionLog = TransactionLog::where('wallet_id', $wallet->id)
                ->where('transaction_reference', $reference)
                ->where('type', 'debit')
                ->where('status', 'pending')
                ->first();

            if ($transactionLog) {
                $transactionLog->update([
                    'status' => 'reverted',
                    'amount_after' => $wallet->amount,
                    'description' => $transactionLog->description . " (Reverted: $reason)",
                ]);
            } else {
                TransactionLog::create_transaction([
                    'service_type' => 'flight_payment_revert',
                    'transaction_reference' => $reference . '_revert',
                    'amount' => $amount,
                    'charges' => 0,
                    'amount_before' => $walletBalanceBefore,
                    'amount_after' => $wallet->amount,
                    'status' => 'success',
                    'wallet_id' => $wallet->id,
                    'provider' => 'wallet',
                    'type' => 'credit',
                    'description' => "Revert flight ticket payment for Booking Number $reference ($reason)",
                ]);
            }

            FlightLogger::log("Wallet debit reverted and transaction updated/created", [
                'user_id' => $userId,
                'amount' => $amount,
                'reference' => $reference,
                'new_balance' => $wallet->amount,
                'reason' => $reason
            ]);

            return [
                'success' => true,
                'message' => 'Wallet debit reverted and logged',
                'data' => [
                    'new_balance' => $wallet->amount,
                    'amount' => $amount,
                ]
            ];
        });
    }

    public function safelyDispatchFlightRevenueSweep(float|string $amountToDebit, TransactionLog $transaction, ?User $user = null): void
    {
        $targetUser = $user ?? Auth::user() ?? $transaction->user;

        try {
            if (!$targetUser) {
                FlightLogger::error('Failed to dispatch flight revenue sweep: user not found', [
                    'transaction_id' => $transaction->id ?? null,
                    'amount'         => $amountToDebit,
                ]);
                return;
            }

            ProcessSafeHavenFlightRevenueSweepJob::dispatch($amountToDebit, $targetUser, $transaction);
        } catch (\Throwable $e) {
            FlightLogger::error("Failed to dispatch revenue sweep job: " . $e->getMessage(), [
                'user_id'        => $targetUser?->id,
                'transaction_id' => $transaction->id ?? null,
                'amount'         => $amountToDebit,
            ]);
        }
    }

}
