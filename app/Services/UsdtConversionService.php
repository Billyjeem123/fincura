<?php

namespace App\Services;

use App\Events\UserNgnDisbursementRequested;
use App\Exceptions\StroUsdtException;
use App\Helpers\UsdtLogger;
use App\Helpers\Utility;
use App\Helpers\VirtualLogger;
use App\Jobs\ProcessSafeHavenNgnRevenueSweepJob;
use App\Jobs\ProcessStrowalletUsdRevenueSweepJob;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\UsdtTransaction;
use App\Models\UsdtWallet;
use App\Models\Wallet;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Throwable;

class UsdtConversionService
{

    /**
     * Executes atomic FX conversion between USDT and NGN wallets with post-commit
     * SafeHaven settlement (NGN_TO_USDT) or user disbursement (USDT_TO_NGN).
     *
     * @throws LockTimeoutException
     */
    public function convertCurrency(
        int $userId,
        float|string $amount,
        string $direction = 'USDT_TO_NGN',
        ?string $idempotencyKey = ''
    ): array {
        $idempotencyKey = (string) ($idempotencyKey ?? '');
        $afterCommit = null;

        VirtualLogger::log('[CONVERT-STAGE-1] Initiating conversion', [
            'user_id'         => $userId,
            'amount'          => $amount,
            'direction'       => $direction,
            'idempotency_key' => $idempotencyKey,
        ]);

        $result = Utility::executeWithWalletLock(function () use ($userId, $amount, $direction, $idempotencyKey, &$afterCommit) {
            return DB::transaction(function () use ($userId, $amount, $direction, $idempotencyKey, &$afterCommit) {

                # User-scoped DB idempotency guard inside the wallet lock
                if ($idempotencyKey !== '') {
                    $existing = TransactionLog::where('user_id', $userId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->where('service_type', 'conversion')
                        ->first();

                    if ($existing) {
                        $meta = $this->getMeta($existing);
                        return [
                            'success' => true,
                            'message' => 'Conversion already processed',
                            'data'    => [
                                'direction'   => $meta['direction'] ?? $direction,
                                'rate'        => $meta['customer_rate'] ?? null,
                                'reference'   => $existing->transaction_reference,
                                'amount'      => $existing->amount,
                                'duplicate'   => true,
                            ],
                        ];
                    }
                }

                // STAGE 2: User & Wallet Retrieval & Locking
                $user = User::find($userId);
                if (!$user) {
                    throw new StroUsdtException('User not found');
                }

                if ($user->is_account_restricted || $user->is_ban) {
                    throw new StroUsdtException('Your account is currently restricted from performing conversions.');
                }

                $wallet     = Wallet::where('user_id', $userId)->lockForUpdate()->first();
                $usdtWallet = UsdtWallet::where('user_id', $userId)->lockForUpdate()->first();

                VirtualLogger::log('[CONVERT-STAGE-2] Wallets locked', [
                    'ngn_wallet_id'  => $wallet?->id,
                    'ngn_balance'    => $wallet?->amount,
                    'usdt_wallet_id' => $usdtWallet?->id,
                    'usdt_balance'   => $usdtWallet?->balance,
                ]);

                if (!$wallet || !$usdtWallet) {
                    VirtualLogger::log('[CONVERT-ERROR] Wallets not found', ['user_id' => $userId]);
                    throw new StroUsdtException('Wallets not found for user');
                }

                if ($wallet->status === 'locked') {
                    throw new StroUsdtException('Your NGN wallet is currently locked.');
                }

                // STAGE 3: Authoritative FX Quote Retrieval & Calculation
                $fxQuote = $this->getFxQuote($direction, (string) $amount);

                VirtualLogger::log('[CONVERT-STAGE-3] Exchange quote payload', [
                    'quote' => $fxQuote,
                ]);

                $customerRate       = $fxQuote['customer_rate'];
                $providerRate       = $fxQuote['provider_rate'];
                $markupPercent      = $fxQuote['markup_percent'];
                $converted          = $fxQuote['customer_amount'];
                $providerEquivalent = $fxQuote['provider_equivalent'];
                $revenue            = $fxQuote['billvault_revenue'];
                $amountStr          = (string) $amount;


                // =========================================================================
                // DIRECTION 1: USDT TO NGN (CUSTOMER SELLING USDT)
                // =========================================================================
                if ($direction === 'USDT_TO_NGN') {
                    VirtualLogger::log('[CONVERT-STAGE-4A] Processing USDT_TO_NGN execution');

                    $convertedNgn = bcadd((string) $converted, '0', 2);
                    if (bccomp($convertedNgn, '0.00', 2) <= 0) {
                        throw new StroUsdtException('Invalid NGN payout amount');
                    }

                    $debitResult = UsdtWallet::debit($usdtWallet->user_id, $amountStr);

                    $walletBalanceBefore = bcadd((string) $wallet->amount, '0', 2);
                    $usdtBalanceBefore   = $debitResult['before'];

                    // Credit NGN wallet with exact 2-decimal payout amount
                    $wallet->amount = bcadd($walletBalanceBefore, $convertedNgn, 2);
                    $wallet->save();

                    $revenueNgn = bccomp((string) $revenue, '0.00', 2) > 0
                        ? bcadd((string) $revenue, '0', 2)
                        : '0.00';

                    VirtualLogger::log('[CONVERT-STAGE-4A] Rates & Revenue breakdown', [
                        'customer_rate'     => $customerRate,
                        'provider_rate'     => $providerRate,
                        'markup_percent'    => $markupPercent,
                        'amount_usdt'       => $amountStr,
                        'converted_ngn'     => $convertedNgn,
                        'provider_val_ngn'  => $providerEquivalent,
                        'billvault_revenue' => $revenueNgn,
                    ]);

                    UsdtTransaction::create([
                        'usdt_wallet_id' => $usdtWallet->id,
                        'type'           => 'debit',
                        'action'         => 'convert_to_ngn',
                        'amount'         => $amountStr,
                        'amount_before'  => $usdtBalanceBefore,
                        'amount_after'   => $debitResult['after'],
                        'description'    => "Converted $amountStr USDT to ₦$convertedNgn",
                    ]);

                    $transactionData = TransactionLog::create_transaction([
                        'user_id'         => $userId,
                        'service_type'    => 'conversion',
                        'amount'          => $convertedNgn,
                        'charges'         => $revenueNgn,
                        'amount_before'   => $walletBalanceBefore,
                        'amount_after'    => $wallet->amount,
                        'status'          => 'success',
                        'wallet_id'       => $wallet->id,
                        'provider'        => 'Strowallet',
                        'type'            => 'credit',
                        'idempotency_key' => $idempotencyKey ?: null,
                        'description'     => "Converted $amountStr USDT to ₦$convertedNgn",
                    ]);

                    $transactionRecord = $this->resolveTransactionModel($transactionData);

                    if ($transactionRecord) {
                        if (bccomp((string) $transactionRecord->charges, $revenueNgn, 2) !== 0) {
                            $transactionRecord->update(['charges' => $revenueNgn]);
                        }

                        $metaData = [
                            'direction'            => $direction,
                            'provider'             => $fxQuote['provider'] ?? 'Strowallet',
                            'conversion_id'        => $transactionRecord->id,
                            'quote_id'             => $fxQuote['quote_id'] ?? null,
                            'idempotency_key'      => $idempotencyKey ?: null,
                            'source_currency'      => 'USDT',
                            'destination_currency' => 'NGN',
                            'provider_rate'        => $providerRate,
                            'customer_rate'        => $customerRate,
                            'markup_percent'       => $markupPercent,
                            'source_amount'        => $amountStr,
                            'customer_amount'      => $convertedNgn,
                            'provider_equivalent'  => $providerEquivalent,
                            'billvault_revenue'    => $revenueNgn,
                            'wallet_balance_before'=> $walletBalanceBefore,
                            'wallet_balance_after' => $wallet->amount,
                            'usdt_balance_before'  => $usdtBalanceBefore,
                            'usdt_balance_after'   => $debitResult['after'],
                            'sweep_amount'         => '0.00',
                            'disbursement_amount'  => $convertedNgn,
                            'currency'             => 'NGN',
                        ];

                        $this->mergeMeta($transactionRecord, $metaData);

                        if (bccomp($convertedNgn, '0.00', 2) > 0) {
                            $afterCommit = fn () => $this->safelyDispatchUserDisbursement(
                                amount: $convertedNgn,
                                user: $user,
                                transactionRecord: $transactionRecord,
                                serviceType: 'conversion',
                                narration: "USDT to NGN Conversion Credit - TX #{$transactionRecord->id}"
                            );

                            VirtualLogger::log('[CONVERT-STAGE-8A] User NGN disbursement closure registered for post-commit', [
                                'disbursement_amount' => $convertedNgn,
                                'transaction_id'      => $transactionRecord->id,
                            ]);
                        }
                    }

                    return [
                        'success' => true,
                        'message' => 'Conversion successful',
                        'data'    => [
                            'direction'      => $direction,
                            'rate'           => $customerRate,
                            'usdt_amount'    => $amountStr,
                            'ngn_amount'     => $convertedNgn,
                            'wallet_balance' => $wallet->amount,
                            'usdt_balance'   => $debitResult['after'],
                        ],
                    ];
                }

                // =========================================================================
                // DIRECTION 2: NGN TO USDT (CUSTOMER BUYING USDT)
                // =========================================================================
                if ($direction === 'NGN_TO_USDT') {
                    VirtualLogger::log('[CONVERT-STAGE-4B] Processing NGN_TO_USDT execution');

                    $totalNgnDebited = bcadd((string) $amount, '0', 2);
                    if (bccomp($totalNgnDebited, '0.00', 2) <= 0) {
                        throw new StroUsdtException('Invalid NGN conversion amount');
                    }

                    [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, (float) $totalNgnDebited);
                    if (!$limitOk) {
                        throw new StroUsdtException($limitMessage);
                    }

                    $walletBalanceBefore = bcadd((string) $wallet->amount, '0', 2);
                    if (bccomp($walletBalanceBefore, $totalNgnDebited, 2) < 0) {
                        VirtualLogger::log('[CONVERT-ERROR] Insufficient NGN balance', [
                            'balance'   => $walletBalanceBefore,
                            'requested' => $totalNgnDebited,
                        ]);
                        throw new StroUsdtException('Insufficient NGN balance');
                    }

                    $usdtBalanceBefore = $usdtWallet->balance;

                    // Debit exact 2-decimal NGN amount & credit USDT wallet
                    $wallet->amount      = bcsub($walletBalanceBefore, $totalNgnDebited, 2);
                    $usdtWallet->balance = bcadd((string) $usdtWallet->balance, (string) $converted, 8);
                    $wallet->save();
                    $usdtWallet->save();

                    $feeNgn = bccomp((string) $revenue, '0.00', 2) > 0
                        ? bcadd((string) $revenue, '0', 2)
                        : '0.00';
                    $principalNgn = bcsub($totalNgnDebited, $feeNgn, 2);
                    $totalSweep   = bcadd($principalNgn, $feeNgn, 2); // Strictly equals $totalNgnDebited

                    VirtualLogger::log('[CONVERT-STAGE-4B] Rates & Revenue breakdown', [
                        'customer_rate'     => $customerRate,
                        'provider_rate'     => $providerRate,
                        'markup_percent'    => $markupPercent,
                        'amount_ngn'        => $totalNgnDebited,
                        'principal_ngn'     => $principalNgn,
                        'fee_ngn'           => $feeNgn,
                        'total_sweep'       => $totalSweep,
                        'converted_usdt'    => $converted,
                        'provider_val_ngn'  => $providerEquivalent,
                        'billvault_revenue' => $revenue,
                    ]);

                    $transactionData = TransactionLog::create_transaction([
                        'user_id'         => $userId,
                        'service_type'    => 'conversion',
                        'amount'          => $principalNgn,
                        'charges'         => $feeNgn,
                        'amount_before'   => $walletBalanceBefore,
                        'amount_after'    => $wallet->amount,
                        'status'          => 'success',
                        'wallet_id'       => $wallet->id,
                        'provider'        => 'Strowallet',
                        'type'            => 'debit',
                        'idempotency_key' => $idempotencyKey ?: null,
                        'description'     => "Converted ₦$totalNgnDebited to $converted USDT",
                    ]);

                    UsdtTransaction::create([
                        'usdt_wallet_id' => $usdtWallet->id,
                        'type'           => 'credit',
                        'action'         => 'convert_from_ngn',
                        'amount'         => $converted,
                        'amount_before'  => $usdtBalanceBefore,
                        'amount_after'   => $usdtWallet->balance,
                        'description'    => "Converted ₦$totalNgnDebited to $converted USDT",
                    ]);

                    $transactionRecord = $this->resolveTransactionModel($transactionData);

                    if ($transactionRecord) {
                        if (bccomp((string) $transactionRecord->charges, $feeNgn, 2) !== 0) {
                            $transactionRecord->update(['charges' => $feeNgn]);
                        }

                        $metaData = [
                            'direction'            => $direction,
                            'provider'             => $fxQuote['provider'] ?? 'Strowallet',
                            'conversion_id'        => $transactionRecord->id,
                            'quote_id'             => $fxQuote['quote_id'] ?? null,
                            'idempotency_key'      => $idempotencyKey ?: null,
                            'source_currency'      => 'NGN',
                            'destination_currency' => 'USDT',
                            'provider_rate'        => $providerRate,
                            'customer_rate'        => $customerRate,
                            'markup_percent'       => $markupPercent,
                            'source_amount'        => $totalNgnDebited,
                            'principal_ngn'        => $principalNgn,
                            'customer_amount'      => $converted,
                            'provider_equivalent'  => $providerEquivalent,
                            'billvault_revenue'    => $revenue,
                            'wallet_balance_before'=> $walletBalanceBefore,
                            'wallet_balance_after' => $wallet->amount,
                            'usdt_balance_before'  => $usdtBalanceBefore,
                            'usdt_balance_after'   => $usdtWallet->balance,
                            'sweep_amount'         => $totalSweep,
                            'currency'             => 'NGN',
                        ];

                        $this->mergeMeta($transactionRecord, $metaData);

                        if (bccomp($totalSweep, '0.00', 2) > 0) {
                            $afterCommit = fn () => $this->safelySettleConversionNgnSweep($totalSweep, $user, $transactionRecord);
                            VirtualLogger::log('[CONVERT-STAGE-8B] SafeHaven NGN sweep closure registered for post-commit', [
                                'total_sweep'    => $totalSweep,
                                'transaction_id' => $transactionRecord->id,
                            ]);
                        }
                    }

                    return [
                        'success' => true,
                        'message' => 'Conversion successful',
                        'data'    => [
                            'direction'      => $direction,
                            'rate'           => $customerRate,
                            'ngn_amount'     => $totalNgnDebited,
                            'usdt_amount'    => $converted,
                            'wallet_balance' => $wallet->amount,
                            'usdt_balance'   => $usdtWallet->balance,
                        ],
                    ];
                }

                throw new StroUsdtException('Invalid conversion direction');
            });
        }, 'usdt_conversion', $idempotencyKey);

        // STAGE 9: Post-Commit Execution (runs strictly outside DB transaction)
        if ($afterCommit) {
            VirtualLogger::log('[CONVERT-STAGE-9] Executing post-commit settlement/disbursement callback');
            $afterCommit();
        } else {
            VirtualLogger::log('[CONVERT-STAGE-9-SKIP] No post-commit callback registered');
        }

        return $result;
    }

    /**
     * Authoritative FX Pricing Engine.
     * Calculates customer rates, provider equivalents, and revenue strictly following docs/fx-pricing-spec.md.
     */
    public function getFxQuote(string $direction, float|string $sourceAmount): array
    {
        $from = $direction === 'NGN_TO_USDT' ? 'NGN' : 'USD';
        $to   = $direction === 'NGN_TO_USDT' ? 'USD' : 'NGN';

        $rateResponse = $this->getExchangeRate($from, $to);
        $amountStr    = trim((string) $sourceAmount);

        if (empty($rateResponse['success']) || empty($rateResponse['data']['customer_rate'])) {
            throw new StroUsdtException('Unable to fetch exchange rate');
        }

        $data = $rateResponse['data'];

        $providerRate  = (string) $data['provider_rate'];
        $customerRate  = (string) $data['customer_rate'];
        $markupPercent = (float)  $data['markup_percent'];
        $quoteId       = 'FXQ-' . strtoupper(substr(md5($direction . '|' . $providerRate . '|' . $customerRate . '|' . microtime(true)), 0, 12));

        if ($direction === 'NGN_TO_USDT') {
            // Customer BUY: customer_amount = ngn_amount / customer_buy_rate
            $customerAmount     = bcdiv($amountStr, $customerRate, 8);
            // provider_equivalent = usd_received * provider_rate
            $providerEquivalent = bcmul($customerAmount, $providerRate, 8);
            // billvault_revenue = ngn_amount - provider_equivalent
            $billvaultRevenue   = bcsub($amountStr, $providerEquivalent, 8);

            return [
                'direction'           => $direction,
                'source_currency'     => 'NGN',
                'dest_currency'       => 'USDT',
                'provider'            => 'Strowallet',
                'quote_id'            => $quoteId,
                'provider_rate'       => $providerRate,
                'customer_rate'       => $customerRate,
                'markup_percent'      => $markupPercent,
                'source_amount'       => $amountStr,
                'customer_amount'     => $customerAmount,
                'provider_equivalent' => $providerEquivalent,
                'billvault_revenue'   => $billvaultRevenue,
                'estimated_revenue'   => $billvaultRevenue,
            ];
        }

        if ($direction === 'USDT_TO_NGN') {
            // Customer SELL: customer_amount = usd_amount * customer_sell_rate
            $customerAmount     = bcmul($amountStr, $customerRate, 8);
            // provider_equivalent = usd_amount * provider_rate
            $providerEquivalent = bcmul($amountStr, $providerRate, 8);
            // billvault_revenue = provider_value - ngn_received
            $billvaultRevenue   = bcsub($providerEquivalent, $customerAmount, 8);

            return [
                'direction'           => $direction,
                'source_currency'     => 'USDT',
                'dest_currency'       => 'NGN',
                'provider'            => 'Strowallet',
                'quote_id'            => $quoteId,
                'provider_rate'       => $providerRate,
                'customer_rate'       => $customerRate,
                'markup_percent'      => $markupPercent,
                'source_amount'       => $amountStr,
                'customer_amount'     => $customerAmount,
                'provider_equivalent' => $providerEquivalent,
                'billvault_revenue'   => $billvaultRevenue,
                'estimated_revenue'   => $billvaultRevenue,
            ];
        }

        throw new StroUsdtException('Invalid conversion direction');
    }

    /**
     * Retrieves rates by binding to existing Utility buy/sell methods and dynamic Settings markup.
     */
    public function getExchangeRate(string $from, string $to): array
    {
        try {
            $fromNorm = strtoupper(trim($from)) === 'USDT' ? 'USD' : strtoupper(trim($from));
            $toNorm   = strtoupper(trim($to)) === 'USDT' ? 'USD' : strtoupper(trim($to));

            if ($fromNorm === 'USD' && $toNorm === 'NGN') {
                // Customer SELL: USD/USDT -> NGN
                $rawProviderRate = (string) Utility::getStrowalletSellRate();
                $markupStr       = (string) Settings::get('sell_rate_markup', '1.20');
                $customerRate    = Utility::getAppSellRate($rawProviderRate, $markupStr);
                $markupPercent   = (float) $markupStr;

                return [
                    'success' => true,
                    'message' => "Exchange rate USD to NGN retrieved successfully",
                    'data'    => [
                        'from'           => 'USD',
                        'to'             => 'NGN',
                        'direction'      => 'USDT_TO_NGN',
                        'provider'       => 'Strowallet',
                        'provider_rate'  => $rawProviderRate,
                        'customer_rate'  => $customerRate,
                        'markup_percent' => -$markupPercent,
                        'rate'           => $customerRate,
                    ],
                ];
            }

            if ($fromNorm === 'NGN' && $toNorm === 'USD') {
                // Customer BUY: NGN -> USD/USDT
                $rawProviderRate = (string) Utility::getConversionRate();
                $markupStr       = (string) Settings::get('buy_rate_markup', '1.50');
                $customerRate    = Utility::getAppBuyRate($rawProviderRate, $markupStr);
                $markupPercent   = (float) $markupStr;

                return [
                    'success' => true,
                    'message' => "Exchange rate NGN to USD retrieved successfully",
                    'data'    => [
                        'from'           => 'NGN',
                        'to'             => 'USD',
                        'direction'      => 'NGN_TO_USDT',
                        'provider'       => 'Strowallet',
                        'provider_rate'  => $rawProviderRate,
                        'customer_rate'  => $customerRate,
                        'markup_percent' => $markupPercent,
                        'rate'           => $customerRate,
                    ],
                ];
            }

            return [
                'success' => false,
                'message' => "Unsupported currency pair",
                'data'    => [],
            ];

        } catch (\Exception $e) {
            UsdtLogger::log("Exchange Rate API Error", [
                'error' => $e->getMessage(),
                'from'  => $from,
                'to'    => $to,
            ]);

            return [
                'success' => false,
                'message' => 'Failed to fetch exchange rate',
                'data'    => []
            ];
        }
    }

    private function resolveTransactionModel(mixed $data): ?TransactionLog
    {
        VirtualLogger::log('[RESOLVER-DEBUG] Input type', [
            'type'        => gettype($data),
            'is_instance' => $data instanceof TransactionLog,
            'is_array'    => is_array($data),
        ]);

        if ($data instanceof TransactionLog) {
            return $data;
        }

        if (is_array($data)) {
            if (isset($data['transaction']) && $data['transaction'] instanceof TransactionLog) {
                return $data['transaction'];
            }

            if (isset($data['id'])) {
                return TransactionLog::find($data['id']);
            }
        }

        return null;
    }

    private function getMeta(TransactionLog $row): array
    {
        $meta = $row->fee_sweep_meta;

        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    private function mergeMeta(TransactionLog $row, array $values): array
    {
        $existing = $this->getMeta($row);
        $merged   = array_merge($existing, $values);

        VirtualLogger::log('[MERGE-META-DEBUG] Writing to model', [
            'transaction_id' => $row->id,
            'existing_meta'  => $existing,
            'new_values'     => $values,
            'merged_meta'    => $merged,
        ]);

        $row->fee_sweep_meta = $merged;
        $saved = $row->save();

        VirtualLogger::log('[MERGE-META-DEBUG] Save result', [
            'transaction_id' => $row->id,
            'save_success'   => $saved,
        ]);

        return $merged;
    }

    /**
     * Settles NGN_TO_USDT debited NGN (principal + spread) directly via SafeHavenSettlementService
     * after DB commit, respecting should_sweep and preferred_provider.
     */
    protected function safelySettleConversionNgnSweep(string $totalSweepNgn, User $user, TransactionLog $transaction): void
    {
        try {
            $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
            if ($shouldAutoSweep) {
                $transaction->update(['fee_sweep_status' => 'skipped_auto_sweep']);
                VirtualLogger::log('[CONVERT-SWEEP] Auto-sweep is enabled. Skipping manual NGN sweep.', [
                    'transaction_id' => $transaction->id,
                    'user_id'        => $user->id,
                ]);
                return;
            }

            $preferredProvider = Settings::get('preferred_provider');
            if ($preferredProvider !== 'safehaven') {
                $transaction->update(['fee_sweep_status' => 'skipped_provider']);
                VirtualLogger::log('[CONVERT-SWEEP] Skipped: preferred provider is not safehaven.', [
                    'preferred_provider' => $preferredProvider,
                    'transaction_id'     => $transaction->id,
                ]);
                return;
            }

            $settlementService = app(SafeHavenSettlementService::class);
            $result = $settlementService->settle(
                data: [
                    'transaction_id'   => $transaction->id,
                    'service_type'     => 'conversion',
                    'source'           => 'fx_conversion_sweep',
                    'reference_prefix' => 'FXSWEEP',
                    'narration'        => "NGN to USDT Conversion Sweep - TX #{$transaction->id}",
                ],
                sweepAmount: $totalSweepNgn
            );

            VirtualLogger::log('[CONVERT-SWEEP] SafeHaven settlement result', [
                'transaction_id' => $transaction->id,
                'user_id'        => $user->id,
                'amount'         => $totalSweepNgn,
                'status'         => $result['status'] ?? 'unknown',
                'reference'      => $result['reference'] ?? null,
            ]);
        } catch (Throwable $e) {
            VirtualLogger::error('[CONVERT-SWEEP] Failed to settle NGN conversion sweep: ' . $e->getMessage(), [
                'user_id'        => $user->id,
                'transaction_id' => $transaction->id,
                'amount'         => $totalSweepNgn,
            ]);
        }
    }

    /**
     * Safely dispatches the revenue sweep job without throwing exceptions.
     */
    protected function safelyDispatchRevenueSweep(string $amountToDebit, User $user, TransactionLog $transaction, string $currency): void
    {
        $currency = strtoupper($currency);

        try {
            switch ($currency) {
                case 'NGN':
                    ProcessSafeHavenNgnRevenueSweepJob::dispatch(
                        $amountToDebit,
                        $user,
                        $transaction
                    );
                    break;

                case 'USD':
                    ProcessStrowalletUsdRevenueSweepJob::dispatch(
                        $amountToDebit,
                        $user,
                        $transaction
                    );
                    break;

                default:
                    UsdtLogger::log("Unsupported revenue sweep currency: {$currency}", [
                        'user_id'        => $user->id,
                        'transaction_id' => $transaction->id ?? null,
                        'amount'         => $amountToDebit,
                    ]);
                    break;
            }
        } catch (\Throwable $e) {
            UsdtLogger::log("Failed to dispatch {$currency} revenue sweep job: " . $e->getMessage(), [
                'user_id'        => $user->id,
                'transaction_id' => $transaction->id ?? null,
                'amount'         => $amountToDebit,
            ]);
        }
    }


    private function safelyDispatchUserDisbursement(
        string $amount,
        User $user,
        TransactionLog $transactionRecord,
        string $serviceType = 'conversion',
        ?string $narration = null
    ): void {
        try {
            event(new UserNgnDisbursementRequested(
                user: $user,
                transaction: $transactionRecord,
                amount: $amount,
                serviceType: $serviceType,
                narration: $narration
            ));

            VirtualLogger::log('[CONVERT-DISBURSE-EVENT-DISPATCHED] UserNgnDisbursementRequested fired', [
                'user_id'        => $user->id,
                'transaction_id' => $transactionRecord->id,
                'amount'         => $amount,
                'service_type'   => $serviceType,
            ]);
        } catch (Throwable $e) {
            VirtualLogger::error('[CONVERT-DISBURSE-EVENT-ERROR] Failed to dispatch UserNgnDisbursementRequested', [
                'user_id'        => $user->id,
                'transaction_id' => $transactionRecord->id,
                'amount'         => $amount,
                'error'          => $e->getMessage(),
            ]);
        }
    }
}
