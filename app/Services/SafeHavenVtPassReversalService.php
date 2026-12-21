<?php

namespace App\Services;

use App\Models\User;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Helpers\BillLogger;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SafeHavenVtPassReversalService
{
    protected $service;
    protected $bank_code = "090286"; # SafeHaven Bank Code

    public function __construct(SafeHavenApiService $service)
    {
        $this->service = $service;
    }

    /**
     * Reverses a previous revenue sweep when a background transaction fails/reverses.
     * Moves funds from SafeHaven Revenue Account back to the User's Virtual Account.
     *
     * @param TransactionLog $transaction
     * @param string $totalSweepAmount The exact amount originally swept (Amount + Charges)
     * @return bool
     */
    public function reverseSweep(TransactionLog $transaction, $totalSweepAmount): bool
    {
        # 1. Guard check: If global Auto-Sweep is turned on, skip manual routing reversals
        $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
        if ($shouldAutoSweep) {
            BillLogger::log("[VTPASS-REVERSAL] Auto-sweep active. Manual reversal routing skipped.", [
                'transaction_id' => $transaction->id,
            ]);
            return true;
        }

        # 2. Confirm preferred provider is SafeHaven
        $preferredProvider = Settings::get('preferred_provider');
        if ($preferredProvider !== 'safehaven') {
            BillLogger::log("[VTPASS-REVERSAL] Skipped: preferred provider is not safehaven.", [
                'transaction_id'     => $transaction->id,
                'preferred_provider' => $preferredProvider,
            ]);
            return true;
        }

        # 3. CRITICAL GUARD: Never pull funds from safehaven_revenue_account unless this TX was actually swept in!
        if ($transaction->fee_sweep_status !== 'completed') {
            BillLogger::log("[VTPASS-REVERSAL] Skipped: original transaction was never swept to SafeHaven revenue account.", [
                'transaction_id'   => $transaction->id,
                'fee_sweep_status' => $transaction->fee_sweep_status,
            ]);
            return true;
        }

        $normalizedAmount = bcadd((string) $totalSweepAmount, '0', 2);
        if (bccomp($normalizedAmount, '0.00', 2) <= 0) {
            return true;
        }

        try {
            $user = $transaction->user;
            if (!$user) {
                throw new Exception("Unable to map user instance to reversal context.");
            }

            # 4. Resolve source and destination targets (strictly SafeHaven virtual account)
            $safehavenRevenueAccount = Settings::get('safehaven_revenue_account');
            $userVaRecord = $user->provider_virtual_accounts()
                ->where('provider', 'safehaven')
                ->whereNotNull('account_number')
                ->first();
            $userVirtualAccount = $userVaRecord?->account_number;

            if (!$safehavenRevenueAccount) {
                throw new Exception("Missing safehaven_revenue_account parameter in database settings.");
            }
            if (!$userVirtualAccount) {
                throw new Exception("User #{$user->id} does not possess a valid linked SafeHaven virtual account.");
            }

            BillLogger::log("[VTPASS-REVERSAL] Initiating bank-level reversal for TX #{$transaction->id}", [
                'from_account' => $safehavenRevenueAccount,
                'to_account'   => $userVirtualAccount,
                'amount'       => $normalizedAmount,
            ]);

            # 5. Perform Name Enquiry on the destination (the User's virtual account)
            $userEnquiry = $this->service->nameEnquiry($userVirtualAccount, $this->bank_code);
            if (!$userEnquiry || !isset($userEnquiry['data']['sessionId'])) {
                BillLogger::log("[VTPASS-REVERSAL] Unable to verify user's virtual account routing for reversal", [
                    'from_account' => $safehavenRevenueAccount,
                    'to_account'   => $userVirtualAccount,
                    'amount'       => $normalizedAmount,
                ]);
                throw new Exception("Unable to verify user's virtual account routing for reversal.");
            }

            # 6. Deterministic payment_reference prevents duplicate reversals on retry
            $transferParams = [
                'session_id'           => $userEnquiry['data']['sessionId'],
                'debit_account_number' => $safehavenRevenueAccount,
                'account_number'       => $userVirtualAccount,
                'bank_code'            => $this->bank_code,
                'amount'               => $normalizedAmount,
                'narration'            => "Failed Utility Reversal Sweep - TX #" . $transaction->id,
                'payment_reference'    => 'VTREVERSE-' . $transaction->id,
                'save_beneficiary'     => false,
            ];

            $response = $this->service->executeTransfer($transferParams);

            if (!$response || !isset($response['statusCode']) || $response['statusCode'] != 200) {
                throw new Exception("SafeHaven Reversal Transfer Failed: " . ($response['message'] ?? 'Unknown API Error'));
            }

            $transaction->update(['fee_sweep_status' => 'reversed']);

            SafeHavenSettlementService::invalidateAccountSnapshotFromVirtualAccount($userVaRecord);

            BillLogger::log("[VTPASS-REVERSAL] Successfully pulled ₦{$normalizedAmount} back from Revenue Vault into User Virtual Account.");
            return true;

        } catch (Exception $e) {
            BillLogger::log("[VTPASS-REVERSAL-ERROR] Critical failure reversing bank funds for TX #{$transaction->id}: " . $e->getMessage(), [
                'transaction_id' => $transaction->id,
                'error'          => $e->getMessage(),
            ]);

            return false;
        }
    }
}
