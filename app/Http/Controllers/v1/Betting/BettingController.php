<?php

namespace App\Http\Controllers\v1\Betting;

use App\Events\PushNotificationEvent;
use App\Helpers\BillLogger;
use App\Helpers\PaymentLogger;
use App\Helpers\RedbillerLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Models\PaymentServiceCharges;
use App\Models\PlatformRevenue;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Exception;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;


class BettingController extends Controller
{
    /**
     * @throws LockTimeoutException
     */
    public function fundBettingAccount($validated): JsonResponse
    {
        $user = auth()->user();
        $idempotencyKey = request()->attributes->get('idempotency_key');
        RedbillerLogger::log('[BETTING-FUND] Initiated', ['user_id' => $user->id, 'correlation_id' => $idempotencyKey]);

        // ✅ Wrap with distributed lock
        return response()->json(
            Utility::executeWithWalletLock(function () use ($validated, $user, $idempotencyKey) {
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
                    $reference = 'BET' . strtoupper(Str::random(12));

                    RedbillerLogger::log("[BETTING-FUND-{$reference}] Processing for user {$user->id} - Amount: {$amount}, Charges: {$charges}, Total: {$total}", [
                        'correlation_id' => $idempotencyKey
                    ]);

                    // ✅ Start database transaction
                    return DB::transaction(function () use ($validated, $user, $wallet, $amount, $charges, $total, $idempotencyKey, $reference, &$transactionLog, &$walletDebited) {

                        # Lock wallet for update
                        $wallet = Wallet::where('id', $wallet->id)
                            ->lockForUpdate()
                            ->first();

                        if (!$wallet) {
                            throw new \Exception('Wallet not found');
                        }

                        # Get balance before transaction using bcmath
                        $balanceBefore = bcadd((string) $wallet->amount, '0', 2);
                        $totalStr = bcadd(bcadd((string) $amount, '0', 2), bcadd((string) $charges, '0', 2), 2);

                        RedbillerLogger::log("[BETTING-FUND-{$reference}] Wallet locked - Balance: {$balanceBefore}");

                        # Double-check balance inside lock
                        if (bccomp($balanceBefore, $totalStr, 2) < 0) {
                            return [
                                'status' => 'error',
                                'message' => 'Insufficient wallet balance',
                                'error' => 'Insufficient wallet balance',
                                'status_code' => 400
                            ];
                        }

                        # Pre-debit SafeHaven liquidity check (only when preferred_provider === 'safehaven' && !should_sweep)
                        $preferredProvider = strtolower(trim((string) \App\Models\Settings::get('preferred_provider', '')));
                        $shouldAutoSweep = filter_var(\App\Models\Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
                        if ($preferredProvider === 'safehaven' && !$shouldAutoSweep) {
                            $userVa = $user->provider_virtual_accounts()
                                ->where('provider', 'safehaven')
                                ->whereNotNull('account_number')
                                ->first();
                            if (!$userVa) {
                                return [
                                    'status' => 'error',
                                    'message' => 'No SafeHaven virtual account linked to your profile.',
                                    'error' => 'Missing SafeHaven virtual account',
                                    'status_code' => 400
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
                                    'status' => 'error',
                                    'message' => $liquidity['user_message'] ?? 'Insufficient balance to complete betting funding.',
                                    'error' => 'Insufficient SafeHaven liquidity',
                                    'status_code' => 400
                                ];
                            }
                        }

                        # Create transaction log in pending state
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
                            'amount_after' => $balanceBefore,
                            'status' => 'pending',
                            'provider' => 'redbiller',
                            'channel' => 'api',
                            'currency' => 'NGN',
                            'idempotency_key' => $idempotencyKey,
                            'image' => request()->image,
                            'description' => "Betting account funding for {$validated['product']} - Customer ID: {$validated['customer_id']}",
                            'provider_response' => json_encode([]),
                            'payload' => json_encode([
                                'product' => $validated['product'],
                                'customer_id' => $validated['customer_id'],
                                'phone_no' => $validated['phone_no'],
                                'product_code' => $validated['product'],
                                'amount' => $amount,
                                'reference' => $reference
                            ]),
                        ]);

                        # Debit the wallet using bcmath
                        $wallet->amount = bcsub($balanceBefore, $totalStr, 2);
                        $wallet->save();
                        $walletDebited = true;
                        $newBalance = (string) $wallet->amount;

                        RedbillerLogger::log("[BETTING-FUND-{$reference}] Wallet debited - Before: {$balanceBefore}, After: {$newBalance}");

                        # Update transaction log with new balance
                        $transactionLog->update([
                            'amount_after' => $newBalance,
                            'status' => 'processing'
                        ]);

                        # Make the API call to Redbiller
                        $redbillerResponse = Http::timeout(30)
                            ->withHeaders([
                                'Private-Key' => config('services.redbiller.private_key'),
                                'Content-Type' => 'application/json',
                            ])
                            ->post('https://api.redbiller.com/1.5/bills/betting/account/payment/create', [
                                'product' => $validated['product'],
                                'customer_id' => $validated['customer_id'],
                                'amount' => $amount,
                                'phone_no' => $validated['phone_no'],
                                'callback_url' => route('betting.callback', ['reference' => $reference]),
                                'reference' => $reference
                            ]);

                        # Handle HTTP request failure
                        if (!$redbillerResponse->successful()) {
                            # Refund the wallet since API call failed
                            $wallet->amount = bcadd((string) $wallet->amount, $totalStr, 2);
                            $wallet->save();

                            $transactionLog->update([
                                'status' => 'failed',
                                'fee_sweep_status' => 'skipped_failed',
                                'provider_response' => [
                                    'error' => 'HTTP request failed',
                                    'status_code' => $redbillerResponse->status(),
                                    'response' => $redbillerResponse->body(),
                                    'refunded' => true
                                ],
                                'amount_after' => $wallet->amount
                            ]);

                            RedbillerLogger::log("[BETTING-FUND-{$reference}] HTTP request failed - wallet refunded", [
                                'user_id' => $user->id,
                                'status_code' => $redbillerResponse->status(),
                                'error' => $redbillerResponse->body(),
                                'amount_refunded' => $total
                            ]);

                            return [
                                'status' => 'error',
                                'message' => 'Payment failed - amount refunded to wallet',
                                'error' => 'Provider service unavailable',
                                'status_code' => 500
                            ];
                        }

                        $responseData = $redbillerResponse->json();

                        # Check API business logic success
                        $isApiSuccess = isset($responseData['response']) &&
                            $responseData['response'] == 200 &&
                            isset($responseData['status']) &&
                            ($responseData['status'] === 'true' || $responseData['status'] === true);

                        if ($isApiSuccess) {
                            # Success - create 3D authentication pointer file
                            $this->create3DAuthPointer($reference, $user->id, $amount, $transactionLog->id);

                            $charge = $responseData['details']['charge'] ?? 0;

                            $transactionLog->update([
                                'status' => 'successful',
                                'provider_response' => $responseData,
                                'fee' => $charge
                            ]);

                            $this->sendPushNotification(
                                $user,
                                'Betting account funding successful',
                                "Your betting account has been funded successfully!"
                            );

                            $this->recordBettingCharges($responseData, $user, $reference, $amount, $charges);

                            RedbillerLogger::log("[BETTING-FUND-{$reference}] Completed successfully", [
                                'user_id' => $user->id,
                                'amount' => $amount,
                                'wallet_balance_after' => $newBalance
                            ]);

                            # Dispatch post-commit SafeHaven revenue sweep to safehaven_revenue_account
                            $freshTx = $transactionLog->fresh();
                            DB::afterCommit(function () use ($totalStr, $user, $freshTx) {
                                \App\Jobs\ProcessSafeHavenBettingRevenueSweepJob::dispatch(
                                    $totalStr,
                                    $user,
                                    $freshTx
                                );
                            });

                            return [
                                'status' => 'success',
                                'message' => 'Betting account funding initiated successfully',
                                'data' => [
                                    'reference' => $reference,
                                    'amount' => $amount,
                                    'transaction_id' => $transactionLog->id,
                                    'wallet_balance' => $newBalance,
                                    'customer_profile' => $responseData['details']['profile'] ?? null,
                                    'transaction_status' => $responseData['meta']['status'] ?? 'Pending',
                                    'redbiller_response' => $responseData
                                ],
                                'status_code' => 200
                            ];

                        } else {
                            # API returned 200 but business logic failed - refund wallet
                            $wallet->amount = bcadd((string) $wallet->amount, $totalStr, 2);
                            $wallet->save();

                            $errorMessage = $responseData['message'] ?? 'Unknown error from provider';

                            $transactionLog->update([
                                'status' => 'failed',
                                'fee_sweep_status' => 'skipped_failed',
                                'provider_response' => array_merge(is_array($responseData) ? $responseData : [], ['refunded' => true]),
                                'amount_after' => $wallet->amount
                            ]);

                            RedbillerLogger::log("[BETTING-FUND-{$reference}] Business logic failed - wallet refunded", [
                                'user_id' => $user->id,
                                'api_message' => $errorMessage,
                                'amount_refunded' => $total,
                                'correlation_id' => $idempotencyKey
                            ]);

                            return [
                                'status' => 'error',
                                'message' => 'Payment failed - amount refunded to wallet',
                                'error' => $errorMessage,
                                'status_code' => 400
                            ];
                        }
                    });

                } catch (ValidationException $e) {
                    RedbillerLogger::error("[BETTING-FUND-{$reference}] Validation failed", [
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

                } catch (TransferException $e) {
                    RedbillerLogger::error("[BETTING-FUND-{$reference}] Transfer exception", [
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                        'correlation_id' => $idempotencyKey
                    ]);

                    return [
                        'status' => 'error',
                        'message' => $e->getMessage(),
                        'status_code' => $e->getCode()
                    ];

                } catch (Exception $e) {
                    RedbillerLogger::error("[BETTING-FUND-{$reference}] Exception", [
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString()
                    ]);

                    return [
                        'status' => 'error',
                        'message' => 'An error occurred while processing your request',
                        'status_code' => 500
                    ];
                }


            }, 'BETTING-FUND', $idempotencyKey)
            , $responseData['status_code'] ?? 200); // Extract status code from response
    }


    /**
     * Helper method to create 3D authentication pointer file
     */
    private function create3DAuthPointer($reference, $userId, $amount, $transactionId): void
    {
        try {
            $base = public_path('redbiller');
            $hook = '3D-Authentication-Hook';
            $hookPath = $base . '/' . $hook;

            if (!File::exists($hookPath)) {
                File::makeDirectory($hookPath, 0755, true);
            }

            $pointerPath = $hookPath . '/' . $reference;
            File::put($pointerPath, json_encode([
                'reference' => $reference,
                'user_id' => $userId,
                'amount' => $amount,
                'transaction_id' => $transactionId,
                'created_at' => now()->toISOString()
            ]));
        } catch (Exception $e) {
            # Log error but don't fail the transaction
            RedbillerLogger::log('Failed to create 3D auth pointer', [
                'reference' => $reference,
                'error' => $e->getMessage()
            ]);
        }
    }



    /**
     * Credit wallet (for refunds)
     */
    private function creditWallet($wallet, $amount, $reference)
    {
        try {
            $wallet->increment('amount', $amount);

            # Log the refund
            RedbillerLogger::log('Wallet refund processed', [
                'wallet_id' => $wallet->id,
                'amount' => $amount,
                'reference' => $reference,
                'new_balance' => $wallet->fresh()->amount
            ]);

            return true;
        } catch (Exception $e) {
            RedbillerLogger::log('Failed to refund wallet', [
                'wallet_id' => $wallet->id,
                'amount' => $amount,
                'reference' => $reference,
                'error' => $e->getMessage()
            ]);

            return false;
        }
    }


    public function bettingCallback(Request $request): JsonResponse
    {
        try {
            $reference = $request->input('reference');
            $status = $request->input('status');

            if (!$reference) {
                return response()->json(['status' => 'error', 'message' => 'Reference required'], 400);
            }

            $finalStatus = in_array(strtolower((string) $status), ['successful', 'success'], true) ? 'successful' : 'failed';
            $afterCommit = null;
            $processedTx = null;

            DB::transaction(function () use ($reference, $finalStatus, $request, &$afterCommit, &$processedTx) {
                $transaction = TransactionLog::where('transaction_reference', $reference)
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    return;
                }

                # Idempotency guard: never double-settle or double-refund terminal transactions
                if (in_array($transaction->status, ['successful', 'success', 'failed', 'refunded'], true)) {
                    $processedTx = $transaction;
                    return;
                }

                $existingResp = is_array($transaction->provider_response)
                    ? $transaction->provider_response
                    : (json_decode((string) $transaction->provider_response, true) ?? []);

                $wasSwept = ($transaction->fee_sweep_status === 'completed');
                $totalAmount = bcadd((string) $transaction->amount, (string) ($transaction->charges ?? '0'), 2);

                $updates = [
                    'status' => $finalStatus,
                    'provider_response' => array_merge($existingResp, $request->all()),
                ];

                if ($finalStatus === 'failed') {
                    $wallet = Wallet::whereKey($transaction->wallet_id)->lockForUpdate()->first();
                    if ($wallet) {
                        $wallet->amount = bcadd((string) $wallet->amount, $totalAmount, 2);
                        $wallet->save();

                        RedbillerLogger::log('Wallet credited back due to failed betting transaction (amount + charges)', [
                            'wallet_id' => $wallet->id,
                            'amount' => $totalAmount,
                            'reference' => $reference,
                        ]);
                    }

                    if ($transaction->fee_sweep_status === null) {
                        $updates['fee_sweep_status'] = 'skipped_failed';
                    }

                    $transaction->update($updates);
                    $freshTx = $transaction->fresh();

                    if ($wasSwept) {
                        $afterCommit = fn () => app(\App\Services\SafeHavenVtPassReversalService::class)
                            ->reverseSweep($freshTx, $totalAmount);
                    }
                } else {
                    $transaction->update($updates);
                    $freshTx = $transaction->fresh();
                    $user = $freshTx->user;
                    if ($user) {
                        $afterCommit = fn () => \App\Jobs\ProcessSafeHavenBettingRevenueSweepJob::dispatch(
                            $totalAmount,
                            $user,
                            $freshTx
                        );
                    }
                }

                $processedTx = $transaction;
            });

            if (!$processedTx) {
                RedbillerLogger::log('Callback received for unknown transaction', ['reference' => $reference]);
                return response()->json(['status' => 'error', 'message' => 'Transaction not found'], 404);
            }

            if (is_callable($afterCommit)) {
                try {
                    $afterCommit();
                } catch (\Throwable $sweepEx) {
                    RedbillerLogger::error('Post-commit betting callback settlement failed', [
                        'reference' => $reference,
                        'error' => $sweepEx->getMessage(),
                    ]);
                }
            }

            # Clean up pointer file
            $base = public_path('redbiller');
            $hook = '3D-Authentication-Hook';
            $pointerPath = $base . '/' . $hook . '/' . $reference;

            if (File::exists($pointerPath)) {
                File::delete($pointerPath);
            }

            RedbillerLogger::log('Betting callback processed', [
                'reference' => $reference,
                'status' => $finalStatus,
                'transaction_id' => $processedTx->id
            ]);

            return response()->json(['status' => 'success']);

        } catch (Exception $e) {
            RedbillerLogger::log('Betting callback error', [
                'error' => $e->getMessage(),
                'request_data' => $request->all()
            ]);

            return response()->json(['status' => 'error'], 500);
        }
    }

    public function getBetSites(): JsonResponse
    {
        try {
            $redbillerResponse = Http::timeout(30)->withHeaders([
                'Private-Key' => config('services.redbiller.private_key'),
                'Content-Type' => 'application/json',
            ])->get('https://api.redbiller.com/1.5/bills/betting/providers/list');


            RedbillerLogger::log('Get bet sites response', [
                'status_code' => $redbillerResponse->status(),
                'body' => $redbillerResponse->body(),
                'json' => $redbillerResponse->json(),
            ]);

            if ($redbillerResponse->successful()) {
                return response()->json([
                    'status' => 'success',
                    'data' => $redbillerResponse->json()
                ]);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch betting providers'
            ], 200);

        } catch (Exception $e) {
            RedbillerLogger::log('Get bet sites error', ['error' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'Service temporarily unavailable'
            ], 500);
        }
    }

    public function verifyBettingAccount($data): JsonResponse
    {
        try {

            $redbillerResponse = Http::timeout(30)->withHeaders([
                'Private-Key' => config('services.redbiller.private_key'),
                'Content-Type' => 'application/json',
            ])->post('https://api.redbiller.com/1.5/bills/betting/account/verify', [
                'product' => $data['product'],
                'customer_id' => $data['customer_id'],
            ]);

            if ($redbillerResponse->successful()) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Account verification completed',
                    'data' => $redbillerResponse->json(),
                ]);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'Account verification failed',
                'error' => $redbillerResponse->body()
            ], 400);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);

        } catch (Exception $e) {
            RedbillerLogger::log('Betting account verification error', [
                'error' => $e->getMessage(),
                'request' => []
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Verification service temporarily unavailable'
            ], 500);
        }
    }

    public function getBettingTransactionHistory(Request $request): JsonResponse
    {
        try {
            $user = auth()->user();
            $perPage = $request->input('per_page', 15);

            $transactions = TransactionLog::where('user_id', $user->id)
                ->where('category', 'betting_fund')
                ->orderBy('created_at', 'desc')
                ->paginate($perPage);

            return response()->json([
                'status' => 'success',
                'data' => $transactions
            ]);

        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch transaction history'
            ], 500);
        }
    }


    /**
     * Validate sender has sufficient balance
     */
    private function validateSufficientBalance($user, float $amount): bool
    {
        $wallet = $user->wallet;
        if (!$wallet) {
            return false;
        }
        return $wallet->amount;
    }


    /**
     * Record platform profit/charges for betting transactions
     *
     * @param array $responseData
     * @param \App\Models\User $user
     * @param string $reference
     * @param float $amount
     * @param float $charges
     * @return void
     */
    private function recordBettingCharges(array $responseData, $user, string $reference, float $amount, float $charges): void
    {
        try {
            $charge = (float)($responseData['details']['charge'] ?? $charges);
            $profit = $charge; // You can modify if markup/profit formula changes

            PlatformRevenue::create([
                'user_id'         => $user->id,
                'transaction_id'  => $reference,
                'product_name'    => $responseData['details']['product'] ?? 'Betting Funding',
                'type'            => 'betting_fund',
                'status'          => 'successful',
                'amount'          => $amount,
                'commission'      => $charge,
                'profit'          => $profit,
                'platform'        => 'redbiller',
                'platform_charges' => request()->charge ?? 0,
                'unique_element'  => $responseData['details']['customer_id'] ?? null,
                'channel'         => 'api',
                'response_code'   => $responseData['response'] ?? null,
                'transaction_date'=> now(),
                'raw_response'    => $responseData,
            ]);
        } catch (\Exception $e) {
            RedbillerLogger::log('Error recording betting charges', [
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
        #  Implement your PIN verification logic here
        #  This could be hashed PIN comparison
        return password_verify($pin, $user->pin);
    }



    /**
     * Send push notification safely
     */
    private function sendPushNotification($user, string $title, string $message): void
    {
        if (!$user) return;

        try {
            $options = [
                'category' => 'transaction',
            ];

            event(new PushNotificationEvent($user, $title, $message, $options));
            RedbillerLogger::log("Push notification sent", ['user_id' => $user->id]);
        } catch (\Throwable $e) {
            RedbillerLogger::error("Push notification failed", [
                'error' => $e->getMessage(),
            ]);
        }
    }

}
