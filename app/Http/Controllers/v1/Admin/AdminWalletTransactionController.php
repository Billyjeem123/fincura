<?php

namespace App\Http\Controllers\v1\Admin;

use App\Helpers\FraudLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminWalletRequest;
use App\Models\AdminActivityLog;
use App\Models\TransactionLog;
use App\Models\User;
use App\Notifications\AdminWalletFundedNotification;
use App\Services\ActivityTracker;
use App\Services\FraudDetectionService;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminWalletTransactionController extends Controller
{


    public  $fraudDetection;

    public  $tracker;

    public function __construct(FraudDetectionService $fraudDetection, ActivityTracker $activityTracker)
    {
        $this->fraudDetection = $fraudDetection;
        $this->tracker = $activityTracker;
    }



    public function fund(AdminWalletRequest $request)
    {
        $validated = $request->validated();

        try {
            # Step 1: Get user and wallet
            $user = $this->getUserWithWallet($validated['user_id']);
            if (!$user->wallet) {
                return back()->with('error', 'User wallet not found.');
            }

            $reference = Utility::txRef("in-app", "system");
            $amount = number_format((float) $validated['amount'], 2, '.', '');
            $transaction_type = $validated['transaction_type'];

            $type = $transaction_type === 'credit' ? 'admin_credit' : 'admin_debit';
            $defaultDescription = $transaction_type === 'credit'
                ? 'Manual credit by admin to user wallet'
                : 'Manual debit by admin from user wallet';

            # Step 3: Lock wallet INSIDE transaction and mutate with bcmath
            DB::beginTransaction();

            $lockedWallet = \App\Models\Wallet::where('user_id', $user->id)->lockForUpdate()->first();
            if (!$lockedWallet) {
                DB::rollBack();
                return back()->with('error', 'User wallet not found.');
            }

            $amount_before = number_format((float) $lockedWallet->amount, 2, '.', '');
            $amount_after = $this->applyWalletTransaction($lockedWallet, $amount, $transaction_type);
            $user->setRelation('wallet', $lockedWallet);

            # Step 5: Create transaction log
            $log = $this->logTransaction($user, $validated, $amount, $amount_before, $amount_after, $transaction_type, $reference);

            # Step 6: Track activity
            $baseTrackingData = [
                'user_id' => $user->id,
                'transaction_id' => $log->id,
                'amount' => $amount,
                'provider' => 'admin_in_app_wallet_credit',
                'reference' => $reference,
                'webhook_event' => 'successful',
                'ip' => request()->ip(),
                'processed_at' => now()->toISOString(),
            ];

            $this->tracker->track($type, $defaultDescription, $baseTrackingData);
            AdminActivityLog::track(
                'Wallet',
                ucfirst($transaction_type) . "ed ₦{$amount} on wallet for {$user->first_name} {$user->last_name}"
            );

            DB::commit();

            # Step 7: Notify user AFTER transaction commits
            try {
                $user->notify(new AdminWalletFundedNotification(
                    $user,
                    $amount,
                    $transaction_type,
                    $reference,
                    $validated['description']
                ));
            } catch (\Throwable $notifyEx) {
                Log::warning('Admin wallet notification failed after commit: ' . $notifyEx->getMessage());
            }

            return back()->with('success', 'Wallet successfully ' . $transaction_type . 'ed.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin wallet funding failed: ' . $e->getMessage());
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Check transaction limits
     */
    public function checkTransactionLimits(User $sender, float $amount): void
    {
        [$limitOk, $limitMessage] = TransactionLog::checkLimits($sender, $amount);
        if (!$limitOk) {
            throw new TransferException($limitMessage, 403);
        }
    }



    /**
     * Perform fraud detection checks
     */
    private function performFraudChecks($user, $amount)
    {
        $fraudCheck = $this->fraudDetection->checkTransaction(
            $user,
            $amount,
            'debit',
            [
                'transaction_type' => 'wallet_transfer_out',
                'recipient_identifier' => "Top up from admin to user " . $user->first_name,
                'reference' => 0000
            ]
        );

        if (!$fraudCheck['passed']) {
            throw new \Exception($fraudCheck['message']);
        }
    }



    /**
     * Log fraud alert
     */
    private function logFraudAlert(array $transferData, array $fraudCheck): void
    {
        FraudLogger::logFraudAlert('Transaction blocked by fraud detection, Transaction doe by admin', [
            'user_id' => $transferData['sender']->id,
            'amount' => $transferData['amount'],
            'fraud_check_id' => $fraudCheck['fraud_check_id'],
            'reason' => $fraudCheck['message']
        ]);
    }


    # Get user and their wallet
    private function getUserWithWallet($userId)
    {
        return User::with('wallet')->findOrFail($userId);
    }

# Apply the wallet operation (credit or debit) using decimal-safe bcmath under row lock
    private function applyWalletTransaction($wallet, string $amount, string $type): string
    {
        $current = number_format((float) $wallet->amount, 2, '.', '');
        $delta = number_format((float) $amount, 2, '.', '');

        if (bccomp($delta, '0.00', 2) <= 0) {
            throw new \Exception('Transaction amount must be greater than zero.');
        }

        if ($type === 'credit') {
            $next = bcadd($current, $delta, 2);
        } elseif ($type === 'debit') {
            if (bccomp($current, $delta, 2) < 0) {
                throw new \Exception('Insufficient wallet balance.');
            }
            $next = bcsub($current, $delta, 2);
        } else {
            throw new \Exception('Unsupported transaction type.');
        }

        $wallet->amount = $next;
        $wallet->save();

        return $next;
    }

# Log the transaction details
    private function logTransaction($user, $validated, $amount, $before, $after, $type, $reference)
    {
        $description = $validated['description'] ?? (
        $type === 'credit'
            ? 'Manual credit by admin to user wallet'
            : 'Manual debit by admin from user wallet'
        );

        return TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $user->wallet->id,
            'amount' => $amount,
            'amount_before' => $before,
            'amount_after' => $after,
            'currency' => 'NGN',
            'description' => $description,
            'status' => 'successful',
            'type' => $type,
            'category' => $validated['funding_type'],
            'service_type' => $validated['funding_type'],
            'purpose' => 'admin_wallet_' . $type,
            'payable_type' => 'App\\Models\\Wallet',
            'payable_id' => $user->wallet->id,
            'provider' => 'admin_manual',
            'transaction_reference' => $reference,
            'channel' => 'manual',
            'paid_at' => now(),
            'provider_response' => json_encode([
                'source' => 'admin_panel',
                'admin_id' => auth('admin')->id(),
                'funding_type' => $validated['funding_type'],
            ]),
        ]);
    }


}
