<?php

namespace App\Http\Controllers\v1\Betting;

use App\Events\PushNotificationEvent;
use App\Helpers\BillLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Jobs\ProcessSafeHavenNgnRevenueSweepJob;
use App\Models\PaymentServiceCharges;
use App\Models\PlatformRevenue;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;



class NCWalletController extends Controller
{
    protected string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = config('services.ncwallet.base_url');
    }


    protected function getBetsitesURL(): array
    {
        $base = config('app.url');

        return [
            'BANGBET' => "{$base}/assets/images/bet/bangbet.jpg",
            'BETKING' => "{$base}/assets/images/bet/betking.jpeg",
            'BETLAND' => "{$base}/assets/images/bet/betland.jpg",
            'BETLION' => "{$base}/assets/images/bet/betlion.jpg",
            'BET9JA' => "{$base}/assets/images/bet/betnaija.jpeg",
            'BETNAIJA' => "{$base}/assets/images/bet/betnaija.jpeg",
            'BETWAY' => "{$base}/assets/images/bet/betway.png",
            'CLOUDBET' => "{$base}/assets/images/bet/cloudbet.jpg",
            'LIVESCOREBET' => "{$base}/assets/images/bet/livescorebet.jpg",
            'MERRYBET' => "{$base}/assets/images/bet/merrybet.jpeg",
            'NAIJABET' => "{$base}/assets/images/bet/naijabet.jpeg",
            'NAIRABET' => "{$base}/assets/images/bet/nairabet.jpg",
            'SPORTYBET' => "{$base}/assets/images/bet/sportybet.png",
            'SUPABET' => "{$base}/assets/images/bet/supabet.jpg",
        ];
    }

    /**
     * Helper to get dedicated authentication headers for NC Wallet API
     *
     * @return array
     */
    private function getAuthHeaders(): array
    {
        return [
            'Authorization'    => config('services.ncwallet.secret_key'),
            'trnx_pin'           => config('services.ncwallet.pin'),
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ];
    }

    /**
     * Fund Betting Account via NC Wallet
     *
     * @param GlobalRequest $request
     * @return JsonResponse
     * @throws LockTimeoutException
     */
    public function fundBettingAccount($validated): JsonResponse
    {
        $user = auth()->user();
        $idempotencyKey = request()->attributes->get('idempotency_key');
        BillLogger::log('[NC-BETTING-FUND] Initiated', ['user_id' => $user->id, 'correlation_id' => $idempotencyKey]);
        $responsePayload = Utility::executeWithWalletLock(function () use ($validated, $user, $idempotencyKey) {
            $transactionLog = null;
            $walletDebited = false;
            $reference = null;

            try {
                $amount = $validated['amount'];
                $charges = PaymentServiceCharges::get('betting', 0);
                $total = $amount + $charges;

                # Get user's wallet
                $wallet = $user->wallet;
                if (!$wallet) {
                    return [
                        'status' => 'error',
                        'message' => 'User wallet not found',
                        'status_code' => 400
                    ];
                }
                if (!$this->verifyTransactionPin($user, $validated['transaction_pin'])) {
                    return [
                        'status' => 'error',
                        'message' => 'Invalid transaction PIN',
                        'status_code' => 400
                    ];
                }

                # Validate sender has sufficient balance
                if (!$this->validateSufficientBalance($user, $total)) {
                    return [
                        'status' => 'error',
                        'message' => 'Insufficient wallet balance',
                        'error' => 'Insufficient wallet balance',
                        'status_code' => 400
                    ];
                }

                # Check transaction limits
                [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, $total);
                if (!$limitOk) {
                    return [
                        'status' => 'error',
                        'message' => $limitMessage,
                        'error' => $limitMessage,
                        'status_code' => 403
                    ];
                }

                # Generate unique transaction reference
                $reference = 'NCBET' . strtoupper(Str::random(12));

                BillLogger::log("[NC-BETTING-FUND-{$reference}] Processing for user {$user->id} - Amount: {$amount}, Charges: {$charges}, Total: {$total}", [
                    'correlation_id' => $idempotencyKey
                ]);

                $totalStr = bcadd(bcadd((string) $amount, '0', 2), bcadd((string) $charges, '0', 2), 2);
                $newBalance = '0.00';

                # Phase 1: Atomic debit inside DB transaction & row lock (no external HTTP inside DB lock!)
                $debitPhase = DB::transaction(function () use ($validated, $user, $wallet, $amount, $charges, $totalStr, $idempotencyKey, $reference, &$transactionLog, &$walletDebited, &$newBalance) {
                    $wallet = Wallet::where('id', $wallet->id)->lockForUpdate()->first();
                    if (!$wallet) {
                        throw new \Exception('Wallet not found');
                    }

                    $balanceBefore = bcadd((string) $wallet->amount, '0', 2);
                    BillLogger::log("[NC-BETTING-FUND-{$reference}] Wallet locked - Balance: {$balanceBefore}");

                    if (bccomp($balanceBefore, $totalStr, 2) < 0) {
                        return [
                            'ok' => false,
                            'response' => [
                                'status' => 'error',
                                'message' => 'Insufficient wallet balance',
                                'error' => 'Insufficient wallet balance',
                                'status_code' => 400
                            ],
                        ];
                    }

                    $preferredProvider = strtolower(trim((string) \App\Models\Settings::get('preferred_provider', '')));
                    $shouldAutoSweep = filter_var(\App\Models\Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
                    if ($preferredProvider === 'safehaven' && !$shouldAutoSweep) {
                        $userVa = $user->provider_virtual_accounts()
                            ->where('provider', 'safehaven')
                            ->whereNotNull('account_number')
                            ->first();
                        if (!$userVa) {
                            return [
                                'ok' => false,
                                'response' => [
                                    'status' => 'error',
                                    'message' => 'No SafeHaven virtual account linked to your profile.',
                                    'error' => 'Missing SafeHaven virtual account',
                                    'status_code' => 400
                                ],
                            ];
                        }
                        $liquidity = app(\App\Services\SafeHavenSettlementService::class)->verifyVirtualAccountLiquidity(
                            $userVa,
                            $totalStr,
                            'betting',
                            $user
                        );
                        if (!($liquidity['sufficient'] ?? false)) {
                            return [
                                'ok' => false,
                                'response' => [
                                    'status' => 'error',
                                    'message' => $liquidity['user_message'] ?? 'Insufficient balance to complete betting funding.',
                                    'error' => 'Insufficient SafeHaven liquidity',
                                    'status_code' => 400
                                ],
                            ];
                        }
                    }

                    $newBalance = bcsub($balanceBefore, $totalStr, 2);
                    $wallet->amount = $newBalance;
                    $wallet->save();
                    $walletDebited = true;

                    $transactionLog = TransactionLog::create([
                        'user_id' => $user->id,
                        'wallet_id' => $wallet->id,
                        'type' => 'debit',
                        'category' => 'betting_fund',
                        'amount' => $amount,
                        'charges' => $charges,
                        'transaction_reference' => $reference,
                        'service_type' => 'betting-payment',
                        'amount_before' => $balanceBefore,
                        'amount_after' => $newBalance,
                        'status' => 'processing',
                        'provider' => 'ncwallet',
                        'channel' => 'api',
                        'currency' => 'NGN',
                        'idempotency_key' => $idempotencyKey,
                        'image' => request()->image,
                        'description' => "Betting account funding for {$validated['product']} - Customer ID: {$validated['customer_id']}",
                        'provider_response' => [],
                        'payload' => [
                            'product' => $validated['product'],
                            'customer_id' => $validated['customer_id'],
                            'phone_no' => $validated['phone_no'] ?? null,
                            'product_code' => $validated['product'],
                            'amount' => $amount,
                            'reference' => $reference
                        ],
                    ]);

                    BillLogger::log("[NC-BETTING-FUND-{$reference}] Wallet debited - Before: {$balanceBefore}, After: {$newBalance}");

                    return ['ok' => true];
                });

                if (!$debitPhase['ok']) {
                    return $debitPhase['response'];
                }

                # Phase 2: External HTTP call OUTSIDE DB transaction lock
                $ncWalletResponse = null;
                try {
                    $ncWalletResponse = Http::timeout(30)
                        ->withHeaders($this->getAuthHeaders())
                        ->post("{$this->baseUrl}/betting", [
                            'ref_id'         => $reference,
                            'betsite_id'     => (int) $validated['product'],
                            'betting_number' => $validated['customer_id'],
                            'amount'         => $amount,
                            'bypass'         => false,
                        ]);
                } catch (ConnectionException $e) {
                    # Network timeout -> NEVER auto-refund! Leave 'processing' for reconciliation.
                    BillLogger::warning("[NC-BETTING-FUND-{$reference}] Connection timeout — left in processing (no blind refund)", [
                        'user_id' => $user->id,
                        'error'   => $e->getMessage(),
                    ]);

                    return [
                        'status' => 'processing',
                        'message' => 'Betting account funding is being processed. Please check your transaction history shortly.',
                        'data' => [
                            'reference' => $reference,
                            'amount' => $amount,
                            'transaction_id' => $transactionLog->id,
                            'transaction_status' => 'processing',
                        ],
                        'status_code' => 202
                    ];
                }

                # Phase 3: Classify outcome (5xx / 429 = ambiguous -> leave processing; 4xx = definitive pre-execution failure)
                if ($ncWalletResponse->serverError() || $ncWalletResponse->status() === 429) {
                    BillLogger::warning("[NC-BETTING-FUND-{$reference}] Provider 5xx/429 — left in processing (no blind refund)", [
                        'user_id'     => $user->id,
                        'status_code' => $ncWalletResponse->status(),
                    ]);

                    return [
                        'status' => 'processing',
                        'message' => 'Betting account funding is being processed. Please check your transaction history shortly.',
                        'data' => [
                            'reference' => $reference,
                            'amount' => $amount,
                            'transaction_id' => $transactionLog->id,
                            'transaction_status' => 'processing',
                        ],
                        'status_code' => 202
                    ];
                }

                if ($ncWalletResponse->clientError()) {
                    $this->refundRejectedBettingTransaction($user, $transactionLog, $totalStr, $reference, [
                        'error'       => 'HTTP 4xx client rejection',
                        'status_code' => $ncWalletResponse->status(),
                    ]);

                    BillLogger::error("[NC-BETTING-FUND-{$reference}] Definitive 4xx rejection - wallet refunded", [
                        'user_id'     => $user->id,
                        'status_code' => $ncWalletResponse->status(),
                    ]);

                    return [
                        'status' => 'error',
                        'message' => 'Payment failed - amount refunded to wallet',
                        'error' => 'Provider rejected request',
                        'status_code' => 400
                    ];
                }

                $responseData = $ncWalletResponse->json() ?? [];
                $isApiSuccess = isset($responseData['status']) &&
                    (strtolower((string) $responseData['status']) === 'success' || $responseData['status'] === true || $responseData['status'] === 'true');

                if ($isApiSuccess) {
                    $charge = $responseData['data']['charge'] ?? $responseData['charge'] ?? 0;

                    $transactionLog->update([
                        'status'            => 'successful',
                        'provider_response' => $responseData,
                        'fee'               => $charge,
                    ]);

                    $this->sendPushNotification(
                        $user,
                        'Betting account funding successful',
                        'Your betting account has been funded successfully!'
                    );

                    $this->recordBettingCharges($responseData, $user, $reference, $amount, $charges);

                    BillLogger::log("[NC-BETTING-FUND-{$reference}] Completed successfully", [
                        'user_id'              => $user->id,
                        'amount'               => $amount,
                        'wallet_balance_after' => $newBalance,
                    ]);

                    $freshTx = $transactionLog->fresh();
                    $this->dispatchBettingRevenueSweep($totalStr, $user, $freshTx);

                    return [
                        'status' => 'success',
                        'message' => 'Betting account funding initiated successfully',
                        'data' => [
                            'reference'          => $reference,
                            'amount'             => $amount,
                            'transaction_id'     => $transactionLog->id,
                            'wallet_balance'     => $newBalance,
                            'customer_profile'   => $responseData['data']['customer_name'] ?? $responseData['customer_name'] ?? null,
                            'transaction_status' => $responseData['data']['status'] ?? 'Successful',
                        ],
                        'status_code' => 200
                    ];
                }

                # Definitive business-logic rejection on HTTP 200 -> refund atomically
                $errorMessage = $responseData['message'] ?? 'Unknown error from provider';
                $this->refundRejectedBettingTransaction($user, $transactionLog, $totalStr, $reference, is_array($responseData) ? $responseData : []);

                BillLogger::error("[NC-BETTING-FUND-{$reference}] Business logic failed - wallet refunded", [
                    'user_id'        => $user->id,
                    'api_message'    => $errorMessage,
                    'correlation_id' => $idempotencyKey,
                ]);

                return [
                    'status' => 'error',
                    'message' => 'Payment failed - amount refunded to wallet',
                    'error' => $errorMessage,
                    'status_code' => 400
                ];

            } catch (ValidationException $e) {
                BillLogger::error("[NC-BETTING-FUND] Validation failed", [
                    'user_id' => $user->id,
                    'errors' => $e->errors(),
                    'correlation_id' => $idempotencyKey
                ]);

                return [
                    'status' => 'error',
                    'message' => 'Validation failed',
                    'errors' => $e->errors(),
                    'status_code' => 422
                ];

            } catch (Exception $e) {
                BillLogger::error("[NC-BETTING-FUND] Exception", [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);

                return [
                    'status' => 'error',
                    'message' => 'An error occurred while processing your request',
                    'status_code' => 500
                ];
            }

        }, 'NC-BETTING-FUND', $idempotencyKey);

        return response()->json($responsePayload, $responsePayload['status_code'] ?? 200);
    }

    /**
     * Get Betting Platforms/Sites
     *
     * @return JsonResponse
     */
    /**
     * Get Betting Platforms/Sites
     *
     * @return JsonResponse
     */
    public function getBetSites(): JsonResponse
    {
        try {
            $ncWalletResponse = Http::timeout(30)
                ->withHeaders($this->getAuthHeaders())
                ->get("{$this->baseUrl}/service/id/betting");

            if ($ncWalletResponse->successful()) {
                $response = $ncWalletResponse->json();
                $betsites = $this->getBetsitesURL();

                $formattedSites = [];

                if (isset($response['data_list']) && is_array($response['data_list'])) {
                    $formattedSites = array_map(function ($site) use ($betsites) {
                        $companyName = strtoupper(trim($site['betsite_company'] ?? ''));
                        $cleanKey    = preg_replace('/[^A-Z0-9]/', '', $companyName);

                        return [
                            'name'    => $site['betsite_company'] ?? null,
                            'product' => $site['betsite_id'] ?? null,
                            'logo'    => $betsites[$companyName] ?? $betsites[$cleanKey] ?? null,
                        ];
                    }, $response['data_list']);
                }

                return response()->json([
                    'status' => 'success',
                    'data'   => [
                        'details' => $formattedSites,
                    ],
                ]);
            }

            return response()->json([
                'status'  => 'error',
                'message' => 'Failed to fetch betting providers',
            ], 200);

        } catch (\Exception $e) {
            BillLogger::error('Get bet sites error', ['error' => $e->getMessage()]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Service temporarily unavailable',
            ], 500);
        }
    }


    /**
     * Verify Customer Betting Account
     *
     * @param array $data
     * @return JsonResponse
     */
    /**
     * Verify Customer Betting Account
     *
     * @param array $data
     * @return JsonResponse
     */
    public function verifyBettingAccount($data): JsonResponse
    {

        BillLogger::log('Verify betting account',  ['data' => $data]);
        try {
            $ncWalletResponse = Http::timeout(30)
                ->withHeaders($this->getAuthHeaders())
                ->get("{$this->baseUrl}/betting/validation", [
                    'betsite_id'     => $data['product'],
                    'betting_number' => $data['customer_id'],
                ]);

            if ($ncWalletResponse->successful()) {
                $responseData = $ncWalletResponse->json()['data'] ?? [];

                // Split customer name into first name and surname
                $fullName  = trim($responseData['customer_name'] ?? '');
                $nameParts = array_filter(explode(' ', $fullName));

                $firstName = !empty($nameParts) ? array_shift($nameParts) : null;
                $surname   = !empty($nameParts) ? implode(' ', $nameParts) : null;

                $product    = $responseData['betsite_company'] ?? $data['product'] ?? null;
                $customerId = $responseData['betting_number'] ?? $data['customer_id'] ?? null;

                return response()->json([
                    'status'  => 'success',
                    'message' => 'Account verification completed',
                    'data'    => [
                        'response' => 200,
                        'status'   => 'true',
                        'message'  => 'Successful',
                        'details'  => [
                            'product'     => strtoupper($product),
                            'customer_id' => (string) $customerId,
                            'profile'     => [
                                'first_name' => $firstName ? strtoupper($firstName) : null,
                                'surname'    => $surname ? strtoupper($surname) : null,
                                'username'   => $responseData['username'] ?? $surname,
                            ],
                        ],
                    ],
                ]);
            }

            return response()->json([
                'status'  => 'error',
                'message' => 'Account verification failed',
                'error'   => $ncWalletResponse->body()
            ], 400);

        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validation failed',
                'errors'  => $e->errors()
            ], 422);

        } catch (Exception $e) {
            BillLogger::error('Betting account verification error', [
                'error'   => $e->getMessage(),
                'payload' => $data
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Verification service temporarily unavailable'
            ], 500);
        }
    }


    /**
     * Validate sender has sufficient balance
     */
    private function validateSufficientBalance($user,  $amount): bool
    {
        $wallet = $user->wallet;
        if (!$wallet) {
            return false;
        }
        return $wallet->amount >= $amount;
    }

    /**
     * Record platform profit/charges for betting transactions
     */
    private function recordBettingCharges(array $responseData, $user, string $reference, float $amount, float $charges): void
    {
        try {
            $charge = (float)($responseData['data']['charge'] ?? $charges);
            $profit = $charge;

            PlatformRevenue::create([
                'user_id'          => $user->id,
                'transaction_id'   => $reference,
                'product_name'     => $responseData['data']['product_name'] ?? 'NC Wallet Betting Funding',
                'type'             => 'betting_fund',
                'status'           => 'successful',
                'amount'           => $amount,
                'commission'       => $charge,
                'profit'           => $profit,
                'platform'         => 'ncwallet',
                'platform_charges' => $charges,
                'unique_element'   => $responseData['data']['customer_id'] ?? null,
                'channel'          => 'api',
                'response_code'    => $responseData['status'] ?? null,
                'transaction_date' => now(),
                'raw_response'     => $responseData,
            ]);
        } catch (\Exception $e) {
            BillLogger::error('Error recording betting charges', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Verify user's transaction PIN
     */
    private function verifyTransactionPin($user, string $pin): bool
    {
        return password_verify($pin, $user->pin);
    }

    /**
     * Send push notification safely
     */
    private function sendPushNotification($user, string $title, string $message): void
    {
        if (!$user) return;

        try {
            $options = ['category' => 'transaction'];
            event(new PushNotificationEvent($user, $title, $message, $options));
            BillLogger::log("Push notification sent", ['user_id' => $user->id]);
        } catch (\Throwable $e) {
            BillLogger::error("Push notification failed", ['error' => $e->getMessage()]);
        }
    }

    /**
     * Atomically refund a definitively rejected NCWallet betting transaction with full ledger trail.
     */
    private function refundRejectedBettingTransaction(User $user, TransactionLog $transactionLog, string $totalStr, string $reference, array $providerResponse): void
    {
        DB::transaction(function () use ($user, $transactionLog, $totalStr, $reference, $providerResponse) {
            $lockedLog = TransactionLog::whereKey($transactionLog->id)->lockForUpdate()->first();
            if (!$lockedLog || $lockedLog->status !== 'processing') {
                return;
            }

            $lockedLog->update([
                'status'            => 'failed',
                'fee_sweep_status'  => 'skipped_failed',
                'provider_response' => array_merge($providerResponse, ['refunded' => true]),
            ]);

            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
            if ($wallet) {
                $refundBefore = bcadd((string) $wallet->amount, '0', 2);
                $refundAfter = bcadd($refundBefore, $totalStr, 2);
                $wallet->amount = $refundAfter;
                $wallet->save();

                TransactionLog::create([
                    'user_id'               => $user->id,
                    'wallet_id'             => $wallet->id,
                    'type'                  => 'credit',
                    'category'              => 'refund',
                    'service_type'          => 'betting_refund',
                    'amount'                => $totalStr,
                    'amount_before'         => $refundBefore,
                    'amount_after'          => $refundAfter,
                    'status'                => 'successful',
                    'provider'              => 'ncwallet',
                    'channel'               => 'internal',
                    'currency'              => 'NGN',
                    'transaction_reference' => 'betting_refund:' . $reference,
                    'description'           => 'Betting funding refund',
                ]);
            }
        });
    }

    /**
     * Dispatch the SafeHaven betting revenue sweep job.
     */
    private function dispatchBettingRevenueSweep(
        float|string $amount,
        User $user,
        TransactionLog $transaction
    ): void {
        try {
            ProcessSafeHavenNgnRevenueSweepJob::dispatch(
                (string) $amount,
                $user,
                $transaction
            );

            BillLogger::log(
                'Successfully dispatched betting revenue sweep job',
                [
                    'user_id' => $user->getKey(),
                    'transaction_id' => $transaction->getKey(),
                    'amount' => $amount,
                ]
            );

        } catch (\Throwable $e) {
            BillLogger::error(
                'Failed to dispatch betting revenue sweep job',
                [
                    'user_id' => $user->getKey(),
                    'transaction_id' => $transaction->getKey(),
                    'amount' => $amount,
                    'error' => $e->getMessage(),
                ]
            );
        }
    }

}
