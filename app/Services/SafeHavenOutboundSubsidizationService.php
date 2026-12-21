<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\PaymentLogger;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SafeHavenOutboundSubsidizationService
{
    public string $bank_code = '090286';

    private const TERMINAL_SUBSIDY_STATUSES = [
        'completed',
        'skipped_no_subsidy',
        'handled_by_auto_sweep',
    ];

    public function __construct(
        private readonly SafeHavenApiService $service
    ) {
    }

    /**
     * Executes a network fee subsidy for outbound transfers.
     * - Records Stamp Duty and VAT idempotently as individual local wallet debits.
     * - Transfers the absorbed routing fee from the master absorption account into the user's
     *   isolated SafeHaven virtual account without mutating `fee_sweep_status`.
     */
    public function executeOutboundSubsidy(array $data, User $user, TransactionLog $transaction): void
    {
        PaymentLogger::log('[OUTBOUND-SUBSIDY] Starting fee absorption check', [
            'transaction_id' => $transaction->id,
            'user_id'        => $user->id,
        ]);

        // CHECK 1: Early exit if Auto Sweep is active (consistent boolean parsing)
        $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);

        if ($shouldAutoSweep) {
            PaymentLogger::log('[OUTBOUND-SUBSIDY] Auto sweep enabled - skipping master subsidization & user-level charges', [
                'transaction_id' => $transaction->id,
            ]);

            $transaction->update([
                'subsidy_status' => 'handled_by_auto_sweep',
            ]);
            return;
        }

        // CHECK 2: Atomic claim so duplicate/concurrent webhooks cannot double-process
        $claimed = DB::transaction(function () use ($transaction): bool {
            $locked = TransactionLog::whereKey($transaction->id)->lockForUpdate()->first();

            if (!$locked) {
                return false;
            }

            if (in_array($locked->subsidy_status, array_merge(self::TERMINAL_SUBSIDY_STATUSES, ['processing']), true)) {
                return false;
            }

            $locked->update([
                'subsidy_status' => 'processing',
                'subsidy_error'  => null,
            ]);

            return true;
        });

        if (!$claimed) {
            PaymentLogger::log('[OUTBOUND-SUBSIDY] Skipped: already completed or currently processing.', [
                'transaction_id' => $transaction->id,
                'subsidy_status' => $transaction->fresh()?->subsidy_status,
            ]);
            return;
        }

        $transaction->refresh();

        $reference = trim((string) ($data['paymentReference'] ?? ($data['reference'] ?? $transaction->transaction_reference ?? '')));
        if ($reference === '') {
            $this->markSubsidyFailed($transaction, 'Missing payment reference for outbound subsidy.');
            return;
        }

        $providerFee = $this->normalizeAmount($data['fees'] ?? '0');
        $providerVat = $this->normalizeAmount($data['vat'] ?? '0');
        $stampDuty   = $this->normalizeAmount($data['stampDuty'] ?? '0');

        // ----------------------------------------------------------------
        // STEP 1: DEDUCT STAMP DUTY AND VAT IDEMPOTENTLY
        // ----------------------------------------------------------------
        $uncollectedShortfalls = [];

        if (bccomp($stampDuty, '0.00', 2) > 0) {
            $shortfall = $this->deductAndLogCharge($user, $transaction, $stampDuty, 'stamp_duty', 'Stamp Duty', $reference);
            if (bccomp($shortfall, '0.00', 2) > 0) {
                $uncollectedShortfalls['stamp_duty'] = $shortfall;
            }
        }

        if (bccomp($providerVat, '0.00', 2) > 0) {
            $shortfall = $this->deductAndLogCharge($user, $transaction, $providerVat, 'vat', 'Value Added Tax', $reference);
            if (bccomp($shortfall, '0.00', 2) > 0) {
                $uncollectedShortfalls['vat'] = $shortfall;
            }
        }

        $meta = $this->decodeMeta($transaction->subsidy_meta);
        if (!empty($uncollectedShortfalls)) {
            $meta['uncollected_charge_shortfalls'] = $uncollectedShortfalls;
        }

        // ----------------------------------------------------------------
        // STEP 2: ABSORB THE ROUTING FEE FROM MASTER ACCOUNT POOL
        // ----------------------------------------------------------------
        if (bccomp($providerFee, '0.00', 2) <= 0) {
            PaymentLogger::log('[OUTBOUND-SUBSIDY] No routing fee to absorb. Skipping subsidization.', [
                'transaction_id' => $transaction->id,
            ]);

            $transaction->update([
                'subsidy_status' => 'skipped_no_subsidy',
                'subsidy_amount' => '0.00',
                'subsidy_meta'   => $meta,
            ]);
            return;
        }

        $subsidyReference = 'SUB-' . $reference;
        $masterFundingAccount = trim((string) Settings::get('safehaven_fee_absorption_account', ''));
        $virtualAccount = $this->resolveSafeHavenVirtualAccount($user);
        $userVirtualAccountNumber = trim((string) ($virtualAccount?->account_number ?? ''));

        // Persist reference + exact amount BEFORE calling SafeHaven so failures/timeouts are auditable & retryable
        $meta = array_merge($meta, [
            'original_reference' => $reference,
            'destination_va'     => $userVirtualAccountNumber !== '' ? $userVirtualAccountNumber : null,
            'master_account'     => $masterFundingAccount !== '' ? $masterFundingAccount : null,
            'subsidy_amount'     => $providerFee,
            'started_at'         => now()->toISOString(),
        ]);

        $transaction->update([
            'subsidy_reference' => $subsidyReference,
            'subsidy_amount'    => $providerFee,
            'subsidy_meta'      => $meta,
        ]);

        if (!preg_match('/^\d{10}$/', $masterFundingAccount)) {
            $this->markSubsidyFailed($transaction, 'Master fee absorption account configuration is missing or invalid.');
            return;
        }

        if (!preg_match('/^\d{10}$/', $userVirtualAccountNumber)) {
            $this->markSubsidyFailed($transaction, "User #{$user->id} has no valid SafeHaven virtual account for subsidy.");
            return;
        }

        $this->dispatchSubsidyTransfer(
            transaction: $transaction,
            user: $user,
            virtualAccount: $virtualAccount,
            masterFundingAccount: $masterFundingAccount,
            destinationAccount: $userVirtualAccountNumber,
            reference: $reference,
            subsidyReference: $subsidyReference,
            providerFee: $providerFee
        );
    }

    /**
     * Audited retry entry point for failed or needs_review outbound subsidies.
     * Checks SafeHaven transfer status first to avoid double-refunding the routing fee.
     */
    public function retryFailedSubsidy(TransactionLog $transaction): array
    {
        if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
            return ['success' => false, 'status' => 'handled_by_auto_sweep', 'message' => 'Auto-sweep is enabled.'];
        }

        $transaction->refresh();

        if (in_array($transaction->subsidy_status, self::TERMINAL_SUBSIDY_STATUSES, true)) {
            return ['success' => true, 'status' => (string) $transaction->subsidy_status, 'message' => 'Subsidy already settled.'];
        }

        if (!in_array($transaction->subsidy_status, ['failed', 'needs_review'], true)) {
            return ['success' => false, 'status' => (string) ($transaction->subsidy_status ?? 'none'), 'message' => 'Transaction is not in a retryable subsidy state.'];
        }

        $subsidyReference = trim((string) ($transaction->subsidy_reference ?? ''));
        $providerFee      = $this->normalizeAmount($transaction->subsidy_amount ?? '0');

        if ($subsidyReference === '' || bccomp($providerFee, '0.00', 2) <= 0) {
            return ['success' => false, 'status' => 'needs_review', 'message' => 'Missing subsidy reference or amount.'];
        }

        // First verify whether SafeHaven already completed SUB-{$ref} on the earlier attempt
        $verified = $this->verifyExistingSubsidyStatus($transaction, $subsidyReference);
        if ($verified !== null) {
            return $verified;
        }

        $user = $transaction->user;
        if (!$user) {
            return ['success' => false, 'status' => 'failed', 'message' => 'Transaction owner not found.'];
        }

        $originalReference = preg_replace('/^SUB-/', '', $subsidyReference) ?: $subsidyReference;

        // Re-run via executeOutboundSubsidy with zero VAT/stampDuty (already handled idempotently)
        $this->executeOutboundSubsidy([
            'paymentReference' => $originalReference,
            'fees'             => $providerFee,
            'vat'              => '0.00',
            'stampDuty'        => '0.00',
        ], $user, $transaction);

        $transaction->refresh();

        return [
            'success' => $transaction->subsidy_status === 'completed',
            'status'  => (string) $transaction->subsidy_status,
            'message' => $transaction->subsidy_error ?? 'Subsidy retry finished.',
        ];
    }

    /**
     * Executes Name Enquiry + SafeHaven internal transfer for the routing fee refund.
     */
    private function dispatchSubsidyTransfer(
        TransactionLog $transaction,
        User $user,
        object $virtualAccount,
        string $masterFundingAccount,
        string $destinationAccount,
        string $reference,
        string $subsidyReference,
        string $providerFee
    ): void {
        try {
            $nameEnquiryResult = retry(3, function () use ($destinationAccount) {
                $res = $this->service->nameEnquiry($destinationAccount, $this->bank_code);
                if (!is_array($res) || empty($res['data']['sessionId'])) {
                    throw new \RuntimeException('Name enquiry failed or missing sessionId');
                }
                return $res;
            }, 500);

            $sessionId = (string) $nameEnquiryResult['data']['sessionId'];

            $transferParams = [
                'session_id'           => $sessionId,
                'debit_account_number' => $masterFundingAccount,
                'account_number'       => $destinationAccount,
                'bank_code'            => $this->bank_code,
                'amount'               => $providerFee,
                'narration'            => 'Network Base Fee Subsidy - Txn #' . $reference,
                'payment_reference'    => $subsidyReference,
                'save_beneficiary'     => false,
            ];

            $response = retry(3, function () use ($transferParams) {
                $res = $this->service->executeTransfer($transferParams);

                $statusCode   = (int) ($res['statusCode'] ?? 0);
                $responseCode = trim((string) ($res['responseCode'] ?? ($res['data']['responseCode'] ?? '')));

                // Duplicate transmission (NIP 94): stop retrying and verify status instead
                if ($responseCode === '94') {
                    return ['duplicate_94' => true, 'raw' => $res];
                }

                if (!is_array($res) || !in_array($statusCode, [200, 201], true) || $responseCode === '96') {
                    $msg = $res['message'] ?? $res['data']['responseMessage'] ?? 'SafeHaven transfer lock/conflict';
                    throw new \RuntimeException("SafeHaven Transfer Attempt Failed: {$msg}");
                }

                return $res;
            }, 500);

            if (!empty($response['duplicate_94'])) {
                $statusOutcome = $this->verifyExistingSubsidyStatus($transaction, $subsidyReference);
                if ($statusOutcome === null) {
                    $this->markSubsidyNeedsReview($transaction, 'SafeHaven returned duplicate code 94; awaiting status verification.', $response['raw'] ?? null);
                }
                return;
            }

            $providerStatus = strtolower(trim((string) ($response['data']['status'] ?? '')));
            $responseCode   = trim((string) ($response['data']['responseCode'] ?? ($response['responseCode'] ?? '')));

            if ($providerStatus === 'completed' && $responseCode === '00') {
                $meta = $this->decodeMeta($transaction->subsidy_meta);
                $meta['completed_at']      = now()->toISOString();
                $meta['provider_response'] = $response;

                $transaction->update([
                    'subsidy_status' => 'completed',
                    'subsidized_at'  => now(),
                    'subsidy_error'  => null,
                    'subsidy_meta'   => $meta,
                ]);

                $this->invalidateAccountSnapshotCache($virtualAccount);

                PaymentLogger::log('[OUTBOUND-SUBSIDY] Outbound balancing complete. Base fee subsidized.', [
                    'user_id'         => $user->id,
                    'transaction_id'  => $transaction->id,
                    'reference'       => $subsidyReference,
                    'absorbed_amount' => $providerFee,
                ]);
                return;
            }

            // Accepted/pending or unclear payload -> hold in needs_review so retry checks status before resending
            $this->markSubsidyNeedsReview(
                $transaction,
                "Unconfirmed SafeHaven subsidy response (status: '{$providerStatus}', code: '{$responseCode}').",
                is_array($response) ? $response : null
            );
        } catch (Throwable $e) {
            // Keep webhook response 200; record failure on subsidy_status for reconciliation retry
            $this->markSubsidyFailed($transaction, $e->getMessage());

            PaymentLogger::error('[OUTBOUND-SUBSIDY] SafeHaven subsidy process failed after retries', [
                'transaction_id' => $transaction->id,
                'reference'      => $subsidyReference,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    /**
     * Checks SafeHaven /transfers/status for an existing SUB- reference.
     * Returns an outcome array if confirmed completed or still pending; returns null if safe to re-dispatch.
     */
    private function verifyExistingSubsidyStatus(TransactionLog $transaction, string $subsidyReference): ?array
    {
        $statusResult = $this->service->checkTransferStatus($subsidyReference);
        $transportErr = (bool) ($statusResult['transport_error'] ?? true);
        $httpStatus   = (int) ($statusResult['http_status'] ?? 0);
        $body         = is_array($statusResult['body'] ?? null) ? $statusResult['body'] : [];

        if ($transportErr || !in_array($httpStatus, [200, 201], true)) {
            return null;
        }

        $data           = is_array($body['data'] ?? null) ? $body['data'] : [];
        $providerStatus = strtolower(trim((string) ($data['status'] ?? '')));
        $responseCode   = trim((string) ($data['responseCode'] ?? ''));
        $isReversed     = filter_var($data['isReversed'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($providerStatus === 'completed' && $responseCode === '00' && !$isReversed) {
            $meta = $this->decodeMeta($transaction->subsidy_meta);
            $meta['reconciled_completed_at'] = now()->toISOString();
            $meta['provider_response']       = $body;

            $transaction->update([
                'subsidy_status' => 'completed',
                'subsidized_at'  => now(),
                'subsidy_error'  => null,
                'subsidy_meta'   => $meta,
            ]);

            if ($transaction->user && ($va = $this->resolveSafeHavenVirtualAccount($transaction->user))) {
                $this->invalidateAccountSnapshotCache($va);
            }

            return ['success' => true, 'status' => 'completed', 'message' => 'Subsidy confirmed completed by SafeHaven.'];
        }

        if (in_array($providerStatus, ['created', 'pending', 'processing'], true)) {
            $this->markSubsidyNeedsReview($transaction, "Subsidy transfer is still '{$providerStatus}' at SafeHaven.", $body);
            return ['success' => false, 'status' => 'needs_review', 'message' => "Subsidy transfer is still '{$providerStatus}'."];
        }

        return null;
    }

    /**
     * Deducts Stamp Duty or VAT idempotently with zero-floor protection.
     * Returns any uncollected shortfall as a 2-decimal string so reconciliation can account for it.
     */
    private function deductAndLogCharge(
        User $user,
        TransactionLog $parentTransaction,
        string $amount,
        string $serviceType,
        string $description,
        string $reference
    ): string {
        return DB::transaction(function () use ($user, $parentTransaction, $amount, $serviceType, $description, $reference): string {
            $wallet = $user->wallet()->lockForUpdate()->first();

            if (!$wallet) {
                PaymentLogger::error('[OUTBOUND-SUBSIDY] Wallet not found for charge deduction', ['user_id' => $user->id]);
                return $amount;
            }

            $chargeRef = $reference . '-' . strtoupper($serviceType);

            // Idempotency guard: never double-debit the same Stamp Duty or VAT on webhook replay
            if (TransactionLog::where('transaction_reference', $chargeRef)->exists()) {
                PaymentLogger::log("[OUTBOUND-SUBSIDY] Charge {$chargeRef} already logged. Skipping.", [
                    'user_id' => $user->id,
                ]);
                return '0.00';
            }

            $balanceBefore = $this->normalizeAmount($wallet->amount);

            if (bccomp($balanceBefore, '0.00', 2) <= 0) {
                PaymentLogger::warning("[OUTBOUND-SUBSIDY] Wallet balance is zero or negative. Skipping {$serviceType} charge.", [
                    'user_id'         => $user->id,
                    'required_amount' => $amount,
                    'current_balance' => $balanceBefore,
                ]);
                return $amount;
            }

            $actualDeduction = $amount;
            $isPartial       = false;

            if (bccomp($balanceBefore, $amount, 2) < 0) {
                $actualDeduction = $balanceBefore;
                $isPartial       = true;

                PaymentLogger::warning('[OUTBOUND-SUBSIDY] Partial charge applied due to insufficient balance', [
                    'user_id'          => $user->id,
                    'service_type'     => $serviceType,
                    'requested_amount' => $amount,
                    'deducted_amount'  => $actualDeduction,
                    'balance_before'   => $balanceBefore,
                ]);
            }

            $balanceAfter = bcsub($balanceBefore, $actualDeduction, 2);
            $shortfall    = bcsub($amount, $actualDeduction, 2);

            $affectedRows = DB::table('wallets')
                ->where('id', $wallet->id)
                ->where('amount', '>=', $actualDeduction)
                ->update([
                    'amount'     => $balanceAfter,
                    'updated_at' => now(),
                ]);

            if ($affectedRows === 0) {
                PaymentLogger::error('[OUTBOUND-SUBSIDY] DB atomic update failed for charge deduction', [
                    'wallet_id' => $wallet->id,
                    'amount'    => $actualDeduction,
                ]);
                return $amount;
            }

            $verifiedAfter = $this->normalizeAmount($wallet->fresh()->amount);

            $chargeLog = TransactionLog::create([
                'user_id'               => $user->id,
                'wallet_id'             => $wallet->id,
                'type'                  => 'debit',
                'amount'                => $actualDeduction,
                'charges'               => '0.00',
                'image'                 => self::getIconForServiceType($serviceType),
                'category'              => 'charges',
                'transaction_reference' => $chargeRef,
                'service_type'          => $serviceType,
                'amount_before'         => $balanceBefore,
                'amount_after'          => $verifiedAfter,
                'status'                => 'successful',
                'provider'              => 'safehaven',
                'channel'               => 'safehaven',
                'fee_sweep_status'      => 'skipped_no_fee',
                'currency'              => 'NGN',
                'description'           => $description . ($isPartial ? ' (Partial)' : ''),
                'payload'               => [
                    'parent_transaction_id' => $parentTransaction->id,
                    'original_fee'          => $amount,
                    'shortfall'             => $shortfall,
                    'is_partial'            => $isPartial,
                    'processed_at'          => now()->toDateTimeString(),
                ],
            ]);

            if ($parentTransaction->created_at) {
                DB::table('transaction_logs')
                    ->where('id', $chargeLog->id)
                    ->update(['created_at' => $parentTransaction->created_at]);
            }

            PaymentLogger::log("[OUTBOUND-SUBSIDY] Internal charge logged: {$serviceType}", [
                'user_id'         => $user->id,
                'amount_deducted' => $actualDeduction,
                'shortfall'       => $shortfall,
                'amount_before'   => $balanceBefore,
                'amount_after'    => $verifiedAfter,
            ]);

            return $shortfall;
        });
    }

    private function resolveSafeHavenVirtualAccount(User $user): ?object
    {
        $relation = method_exists($user, 'provider_virtual_accounts')
            ? $user->provider_virtual_accounts()
            : $user->virtual_accounts();

        return $relation
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first();
    }

    private function invalidateAccountSnapshotCache(object $virtualAccount): void
    {
        $raw = $virtualAccount->raw_response ?? null;
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
            if (is_string($raw) && $raw !== '') {
                $raw = json_decode($raw, true);
            }
        }

        $accountId = is_array($raw) ? trim((string) ($raw['_id'] ?? '')) : '';
        if ($accountId !== '') {
            Cache::forget("safehaven:account_snapshot:{$accountId}");
        }
    }

    private function markSubsidyFailed(TransactionLog $transaction, string $message): void
    {
        $meta = $this->decodeMeta($transaction->subsidy_meta);
        $meta['failed_at'] = now()->toISOString();

        $transaction->update([
            'subsidy_status' => 'failed',
            'subsidy_error'  => $message,
            'subsidy_meta'   => $meta,
        ]);
    }

    private function markSubsidyNeedsReview(TransactionLog $transaction, string $message, ?array $providerResponse = null): void
    {
        $meta = $this->decodeMeta($transaction->subsidy_meta);
        $meta['needs_review_at']   = now()->toISOString();
        $meta['provider_response'] = $providerResponse;

        $transaction->update([
            'subsidy_status' => 'needs_review',
            'subsidy_error'  => $message,
            'subsidy_meta'   => $meta,
        ]);
    }

    private function decodeMeta(mixed $meta): array
    {
        if (is_array($meta)) {
            return $meta;
        }
        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private function normalizeAmount(mixed $value): string
    {
        if ($value === null || $value === '' || !is_numeric((string) $value)) {
            return '0.00';
        }

        $trimmed = trim((string) $value);
        if (preg_match('/^-?\d+(?:\.\d{1,2})?$/', $trimmed)) {
            return bcadd($trimmed, '0', 2);
        }

        return number_format(round((float) $trimmed, 2), 2, '.', '');
    }

    /**
     * Resolves local CDN or self-hosted asset URLs based on charge service type.
     */
    public static function getIconForServiceType(string $serviceType): string
    {
        $fileName = match (strtolower(trim($serviceType))) {
            'stamp_duty' => 'stamp-duty.png',
            'vat'        => 'vat.png',
            default      => 'charges.png',
        };

        return url("assets/icons/transactions/{$fileName}");
    }
}
