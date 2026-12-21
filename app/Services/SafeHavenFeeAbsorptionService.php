<?php


namespace App\Services;

use App\Helpers\PaymentLogger;
use App\Models\User;
use App\Models\TransactionLog;
use App\Models\Settings;
use Exception;
use Illuminate\Support\Facades\Cache;

class SafeHavenFeeAbsorptionService
{
    /**
     * Class SafeHavenFeeAbsorptionService
     *
     * PURPOSE:
     * This service handles fee absorption (subsidization) when independent virtual wallets are active
     * (i.e., when 'should_sweep' is set to false).
     *
     * BACKGROUND:
     * When automatic central pooling is turned off, deposits sit directly in individual user virtual wallets.
     * However, SafeHaven still deducts an inward processing fee from the transaction. To prevent the
     * end-user from seeing a deficit in their expected deposit balance, this service calculates that exact fee
     * using SafeHaven's official tiered pricing structure. It then automatically executes a transfer
     * from the platform's Master Funding Account directly into the user's virtual account, effectively
     * refunding/absorbing the platform fee on their behalf.
     *
     * FEE TIERS APPLIED:
     * - ₦1 to ₦1,000         -> Flat ₦5
     * - ₦1,001 to ₦10,000    -> 0.5% of transaction amount
     * - ₦10,001 and above    -> Flat ₦50
     */

    public string $bank_code = "090286";

    public function __construct(
        private readonly SafeHavenApiService $service
    )
    {
    }

    public function executeAbsorption( array $data, User $user, TransactionLog $transaction): void
    {
        #  Prevent double processing
        if ($transaction->fee_sweep_status === 'completed') {
            return;
        }

        $transaction->update(['fee_sweep_status' => 'processing']);

        $fee = $this->calculateInwardFee( $transaction->amount);

        if ($fee <= 0) {
            $transaction->update(['fee_sweep_status' => 'skipped_no_fee']);
            return;
        }

        $master_absorption_account = Settings::get('safehaven_fee_absorption_account');
        $user_virtual_account = $data['user_virtual_account'];

        if (empty($master_absorption_account)) {
            $transaction->update(['fee_sweep_status' => 'failed']);
            PaymentLogger::error('[FEE-ABSORPTION] Master funding account is missing in settings.');
            throw new Exception("Fee absorption failed: Master Funding Account configuration missing.");
        }

        #  Validate the destination (the user's virtual account) before transferring
        $nameEnquiryResult = $this->service->nameEnquiry(
            $user_virtual_account,
            $this->bank_code
        );

        if (!$nameEnquiryResult || !isset($nameEnquiryResult['data']['sessionId'])) {
            $transaction->update(['fee_sweep_status' => 'failed']);

            PaymentLogger::error('[FEE-ABSORPTION] User virtual account enquiry failed', [
                'user_virtual_account' => $user_virtual_account,
                'bank_code' => $this->bank_code,
            ]);

            throw new Exception("Unable to verify user virtual account details with SafeHaven.");
        }

        $sessionId = $nameEnquiryResult['data']['sessionId'];

        #  Build parameters: DEBIT the master absorption wallet, CREDIT the user's virtual wallet
        $transferParams = [
            'session_id' => $sessionId,
            'debit_account_number' => $master_absorption_account, #  Debited master wallet
            'account_number' => $user_virtual_account,       #  Credited user wallet
            'bank_code' => $this->bank_code,
            'amount' => $fee,
            'narration' => "Deposit Fee Reversal - Txn #" . $data['reference'],
            'payment_reference' => 'ABS-' . $data['reference'],
            'save_beneficiary' => false,
        ];

        $response = $this->service->executeTransfer($transferParams);

        if (!$response || !isset($response['statusCode']) || $response['statusCode'] != 200) {
            $errorData = $response ?? ['message' => 'No response received from SafeHaven'];

            $transaction->update(['fee_sweep_status' => 'failed']);

            PaymentLogger::error('[FEE-ABSORPTION] SafeHaven transfer API call failed', [
                'user_id' => $user->id,
                'reference' => $data['reference'],
                'response' => $errorData,
            ]);

            throw new Exception("SafeHaven Absorption Failed: " . ($errorData['message'] ?? 'Unknown Error'));
        }

        SafeHavenSettlementService::invalidateAccountSnapshotForUser($user);

        PaymentLogger::log('[FEE-ABSORPTION] Fee successfully refunded to user virtual account', [
            'user_id' => $user->id,
            'reference' => $data['reference'],
            'amount' => $fee
        ]);

        $transaction->update([
            'fee_sweep_status' => 'completed',
            'fee_swept_at' => now(),
            'fee_sweep_reference' => 'ABS-' . $data['reference'],
        ]);
    }

    /**
     * Calculate SafeHaven inward fees based on the provided tiers document.
     */
    public function calculateInwardFee( $amount): float
    {
        if ($amount <= 1000) {
            return 5.0;
        } elseif ($amount <= 10000) {
            return round($amount * 0.005, 2); // 0.5% fee
        } else {
            return 50.0;
        }
    }
}
