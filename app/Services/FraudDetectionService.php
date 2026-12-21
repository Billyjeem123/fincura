<?php

namespace App\Services;

use App\Helpers\FraudLogger;
use App\Models\Admin;
use App\Models\FraudCheck;
use App\Models\TransactionLog;
use App\Models\UsdtTransaction;
use App\Models\UsdtWallet;
use App\Models\User;
use App\Notifications\FraudDetectionNotification;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class FraudDetectionService
{
    private const TOLERANCE_AMOUNT = 5.0; // Works for NGN, tighten if needed for USDT/USD precision

    public function checkTransaction($user, float $amount, string $transactionType = 'debit', array $context = []): array
    {
        $fraudCheckId = $this->generateFraudCheckId();
        $currency = strtoupper($context['currency'] ?? 'NGN');

        try {
            $this->logFraudActivity('fraud_check_started', [
                'fraud_check_id'   => $fraudCheckId,
                'user_id'          => $user->id,
                'amount'           => $amount,
                'currency'         => $currency,
                'transaction_type' => $transactionType,
                'context'          => $context
            ]);

            // Only perform fraud detection on debit transactions
            if ($transactionType !== 'debit') {
                $this->storeFraudCheck(
                    $fraudCheckId,
                    $user->id,
                    $amount,
                    $transactionType,
                    'passed',
                    0,
                    [],
                    [],
                    $context,
                    'none',
                    'Credit transaction - no fraud check needed'
                );

                return $this->buildResponse(true, 'Credit transaction - no fraud check needed', [], $fraudCheckId);
            }

            // Perform dynamic multi-currency fraud analysis
            $fraudAnalysis = $this->performFraudAnalysis($user, $amount, $currency, $fraudCheckId);

            // Determine if fraud was detected
            $fraudDetected = $this->evaluateFraudRisk($fraudAnalysis, $user);

            // Store result
            $this->storeFraudCheck(
                $fraudCheckId,
                $user->id,
                $amount,
                $transactionType,
                $fraudDetected['detected'] ? 'failed' : 'passed',
                $fraudAnalysis['risk_score'],
                $fraudDetected['detected'] ? $fraudDetected['risk_factors'] : [],
                $fraudAnalysis['checks'],
                $context,
                $fraudDetected['action'],
                $fraudDetected['message']
            );

            if ($fraudDetected['detected']) {
                $this->logFraudActivity('fraud_detected', [
                    'fraud_check_id'     => $fraudCheckId,
                    'user_id'            => $user->id,
                    'amount'             => $amount,
                    'currency'           => $currency,
                    'fraud_details'      => $fraudAnalysis,
                    'risk_factors'       => $fraudDetected['risk_factors'],
                    'recommended_action' => $fraudDetected['action']
                ]);

                $this->handleFraudDetection($user, $fraudDetected, $fraudCheckId);

                return $this->buildResponse(
                    false,
                    $fraudDetected['message'],
                    $fraudAnalysis,
                    $fraudCheckId,
                    $fraudDetected['action']
                );
            }

            $this->logFraudActivity('fraud_check_passed', [
                'fraud_check_id' => $fraudCheckId,
                'user_id'        => $user->id,
                'amount'         => $amount,
                'currency'       => $currency,
                'fraud_details'  => $fraudAnalysis
            ]);

            return $this->buildResponse(true, 'Fraud check passed', $fraudAnalysis, $fraudCheckId);

        } catch (Exception $e) {
            $this->logFraudActivity('fraud_check_error', [
                'fraud_check_id' => $fraudCheckId,
                'user_id'        => $user->id,
                'amount'         => $amount,
                'error'          => $e->getMessage()
            ]);

            $this->storeFraudCheck(
                $fraudCheckId,
                $user->id,
                $amount,
                $transactionType,
                'error',
                0,
                ['system_error'],
                [],
                $context,
                'block_transaction',
                'System error during fraud check: ' . $e->getMessage()
            );

            return $this->buildResponse(false, 'System error during fraud check', [], $fraudCheckId, 'block_transaction');
        } catch (Exception $e) {
        }
    }

    private function performFraudAnalysis(User $user, float $amount, string $currency, string $fraudCheckId): array
    {
        FraudLogger::log('Fraud analysis started', [
            'user_id'        => $user->id,
            'amount'         => $amount,
            'currency'       => $currency,
            'fraud_check_id' => $fraudCheckId
        ]);

        $tolerance = ($currency === 'USD') ? 0.01 : self::TOLERANCE_AMOUNT;

        if ($currency === 'USD') {
            // Fetch USD Wallet (usdt_wallets)
            $usdtWallet = UsdtWallet::where('user_id', (string)$user->id)->first();
            $currentBalance = ($usdtWallet->balance ?? 0);

            // Fetch last successful USDT transaction
            $lastLog = UsdtTransaction::where('usdt_wallet_id', $usdtWallet->id ?? 0)
                ->whereIn('status', ['successful', 'success', 'completed'])
                ->orderBy('created_at', 'desc')
                ->first();

            $recordedLogBalance = ($lastLog->amount_after ?? 0);

            // Calculate deposit/debit history for USDT
            $summary = UsdtTransaction::where('usdt_wallet_id', $usdtWallet->id ?? 0)
                ->whereIn('status', ['successful', 'success', 'completed'])
                ->selectRaw("
                    SUM(CASE WHEN action IN ('deposit', 'credit') THEN amount ELSE 0 END) as total_deposits,
                    SUM(CASE WHEN action IN ('withdrawal', 'debit') THEN amount ELSE 0 END) as total_debits
                ")
                ->first();

        } else {
            // Fetch standard NGN Wallet (wallets)
            $currentBalance = ($user->wallet->amount ?? 0);

            // Fetch last successful transaction log filtered by NGN currency
            $lastLog = TransactionLog::where('user_id', $user->id)
                ->where('currency', 'NGN')
                ->whereIn('status', ['successful', 'success'])
                ->orderBy('created_at', 'desc')
                ->first();

            $recordedLogBalance = ($lastLog->amount_after ?? 0);

            // Calculate deposit/debit history for NGN
            $summary = TransactionLog::where('user_id', $user->id)
                ->where('currency', 'NGN')
                ->whereIn('status', ['successful', 'success'])
                ->selectRaw("
                    SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as total_deposits,
                    SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) as total_debits
                ")
                ->first();
        }

        $totalDeposits = ($summary->total_deposits ?? 0);
        $totalDebits = ($summary->total_debits ?? 0);

        $checks = [
            'log_sync_check' => [
                'passed'           => abs($currentBalance - $recordedLogBalance) <= $tolerance,
                'wallet_balance'   => $currentBalance,
                'last_log_balance' => $recordedLogBalance,
                'difference'       => $currentBalance - $recordedLogBalance,
                'description'      => "Checks if the {$currency} wallet matches the last recorded transaction"
            ],

            'debits_vs_deposits' => [
                'passed'         => $totalDebits <= ($totalDeposits + $tolerance),
                'total_debits'   => $totalDebits,
                'total_deposits' => $totalDeposits,
                'difference'     => $totalDebits - $totalDeposits
            ],

            'sufficient_funds_check' => [
                'passed'           => $currentBalance >= $amount,
                'current_balance'  => $currentBalance,
                'requested_amount' => $amount,
                'difference'       => $currentBalance - $amount,
                'description'      => 'Checks if user has sufficient funds for transaction'
            ],

            'untracked_wealth_check' => [
                'passed'      => ($currentBalance - $recordedLogBalance) <= $tolerance,
                'description' => 'Detects balance increases that have no matching transaction log'
            ]
        ];

        $riskScore = $this->calculateRiskScore($checks, $user, $currency);

        return [
            'checks'         => $checks,
            'currency'       => $currency,
            'risk_score'     => $riskScore,
            'user_id'        => $user->id,
            'amount'         => $amount,
            'timestamp'      => now()->toISOString(),
            'fraud_check_id' => $fraudCheckId
        ];
    }

    private function evaluateFraudRisk(array $analysis, User $user): array
    {
        $checks = $analysis['checks'];
        $riskScore = $analysis['risk_score'];
        $riskFactors = [];

        if (!$checks['log_sync_check']['passed']) {
            $riskFactors[] = "Wallet balance mismatch with last {$analysis['currency']} transaction record";
        }

        if (!$checks['debits_vs_deposits']['passed']) {
            $riskFactors[] = "Total {$analysis['currency']} spending exceeds historical deposits";
        }

        if (!$checks['sufficient_funds_check']['passed']) {
            $riskFactors[] = "Insufficient {$analysis['currency']} funds for the requested transaction";
        }

        if (!$checks['untracked_wealth_check']['passed']) {
            $riskFactors[] = "Detected {$analysis['currency']} balance increase without corresponding deposit log";
        }

        $fraudDetected = !empty($riskFactors);
        $action = 'none';
        $message = 'Transaction approved';

        if ($fraudDetected) {
            if ($riskScore >= 80) {
                $action = 'ban_account';
                $message = 'Account suspended due to high-risk activity. Please contact support.';
            } elseif ($riskScore >= 60) {
                $action = 'restrict_account';
                $message = 'Account restricted due to security concerns.';
            } else {
                $action = 'block_transaction';
                $message = 'Transaction cannot be processed at this time.';
            }
        }

        return [
            'detected'     => $fraudDetected,
            'risk_factors' => $riskFactors,
            'risk_score'   => $riskScore,
            'action'       => $action,
            'message'      => $message
        ];
    }

    private function calculateRiskScore(array $checks, User $user, string $currency): int
    {
        $score = 0;

        if (!$checks['log_sync_check']['passed']) {
            $score += 40;
        }

        if (!$checks['untracked_wealth_check']['passed']) {
            $score += 40;
        }

        if (!$checks['debits_vs_deposits']['passed']) {
            $score += 20;
        }

        if (!$checks['sufficient_funds_check']['passed']) {
            $score += 10;
        }

        $logDifference = abs($checks['log_sync_check']['difference'] ?? 0);
        $threshold = ($currency === 'USD') ? 50 : 50000;

        if ($logDifference > $threshold) {
            $score += 20;
        }

        $accountAge = Carbon::now()->diffInDays($user->created_at);
        if ($accountAge < 7 && $score > 0) {
            $score += 10;
        }

        return min($score, 100);
    }

    private function handleFraudDetection(User $user, array $fraudResult, string $fraudCheckId): void
    {
        switch ($fraudResult['action']) {
            case 'ban_account':
                $user->update([
                    'is_account_restricted' => 1,
                    'reason_restriction'    => $fraudResult['risk_factors'],
                    'is_ban'                => 1,
                    'restriction_date'      => now(),
                    'view'                  => 0
                ]);
                $this->notifyAdmins($user, $fraudResult, $fraudCheckId, $fraudResult['action']);
                break;

            case 'restrict_account':
                $user->update([
                    'is_account_restricted' => 1,
                    'restriction_date'      => now(),
                    'reason_restriction'    => $fraudResult['risk_factors'],
                ]);
                $this->notifyAdmins($user, $fraudResult, $fraudCheckId, $fraudResult['action']);
                break;

            case 'block_transaction':
                $user->update([
                    'reason_restriction' => $fraudResult['risk_factors'],
                ]);
                $this->notifyAdmins($user, $fraudResult, $fraudCheckId, $fraudResult['action']);
                break;
        }
    }

    private function storeFraudCheck(
        string $fraudCheckId,
        int    $userId,
        float  $amount,
        string $transactionType,
        string $status,
        int    $riskScore,
        array  $riskFactors,
        array  $checkDetails,
        array  $context,
        string $actionTaken,
        string $message
    ): void {
        try {
            FraudCheck::create([
                'fraud_check_id'   => $fraudCheckId,
                'user_id'          => $userId,
                'amount'           => $amount,
                'transaction_type' => $transactionType,
                'status'           => $status,
                'risk_score'       => $riskScore,
                'risk_factors'     => $riskFactors,
                'check_details'    => $checkDetails,
                'context'          => $context,
                'action_taken'     => $actionTaken,
                'message'          => $message,
                'ip_address'       => request()->ip(),
                'user_agent'       => request()->userAgent()
            ]);
        } catch (Exception $e) {
            $this->logFraudActivity('fraud_check_storage_error', [
                'fraud_check_id' => $fraudCheckId,
                'user_id'        => $userId,
                'error'          => $e->getMessage()
            ]);
            throw $e;
        }
    }

    private function notifyAdmins(User $user, array $fraudResult, string $fraudCheckId, string $action): void
    {
        try {
            $admins = Admin::getSuperAdmin();
            if ($admins->count() > 0) {
                Notification::send($admins, new FraudDetectionNotification($user, $fraudResult, $fraudCheckId, $action));
            }
        } catch (Exception $e) {
            Log::error("Failed to send fraud notifications: " . $e->getMessage());
        }
    }

    private function logFraudActivity(string $activity, array $data): void
    {
        Log::channel('fraud')->info($activity, [
            'timestamp'  => Carbon::now()->toISOString(),
            'activity'   => $activity,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'data'       => $data
        ]);
    }

    private function generateFraudCheckId(): string
    {
        return 'FRAUD_' . strtoupper(uniqid()) . '_' . time();
    }

    private function buildResponse(bool $passed, string $message, array $details, string $fraudCheckId, string $action = 'none'): array
    {
        return [
            'passed'         => $passed,
            'message'        => $message,
            'details'        => $details,
            'fraud_check_id' => $fraudCheckId,
            'action'         => $action,
            'timestamp'      => Carbon::now()->toISOString()
        ];
    }
}
