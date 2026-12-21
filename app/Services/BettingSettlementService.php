<?php
declare(strict_types=1);

namespace App\Services;

use App\Helpers\RedBillerLogger;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BettingSettlementService
{
    public function __construct(
        protected SafeHavenRevenueSweepService $safeHavenSweep
    ) {}

    /**
     * Sweeps collected betting revenue from sub-wallets to the SafeHaven corporate revenue account.
     *
     * @param string $amount
     * @param User $user
     * @param TransactionLog $transaction
     * @return array
     */
    public function dispatchBettingToSafeHaven(
        string $amount,
        User $user,
        TransactionLog $transaction
    ): array {
        try {
            $preferredProvider = Settings::get('preferred_provider');
            $shouldAutoSweep = (bool) Settings::get('should_sweep');

            if ($shouldAutoSweep) {
                $transaction->update(['fee_sweep_status' => 'handled_by_auto_sweep']);

                RedBillerLogger::log('[REVENUE-SWEEP] Auto-sweep is enabled. Skipping manual sweep.', [
                    'transaction_id' => $transaction->id,
                    'user_id'        => $user->id,
                ]);

                return ['success' => true, 'message' => 'Skipped: handled by auto-sweep'];
            }

            if ($preferredProvider !== 'safehaven') {
                RedBillerLogger::log('[REVENUE-SWEEP] Skipped: Unsupported or mismatched provider.', [
                    'preferred_provider' => $preferredProvider,
                    'transaction_id'     => $transaction->id,
                ]);

                return ['success' => true, 'message' => 'Skipped: Unsupported or mismatched provider'];
            }

            # 1. Normalize amount using strict bcmath string scaling
            $fee = $this->normalizeAmount($amount, 2);
            if (bccomp($fee, '0', 2) <= 0) {
                return ['success' => true, 'message' => 'Skipped: no betting revenue amount to sweep'];
            }

            # 2. Check status without pre-marking 'processing' (SafeHavenSettlementService handles atomic locking & state transition)
            $row = TransactionLog::whereKey($transaction->getKey())->first();
            if (!$row || in_array($row->fee_sweep_status, ['completed', 'processing'], true)) {
                return ['success' => true, 'message' => 'Skipped: already handled or in progress'];
            }

            $accountNumber = $user->virtual_accounts()->first()?->account_number;

            if (!$accountNumber) {
                $row->update(['fee_sweep_status' => 'failed', 'fee_sweep_error' => 'Source virtual account not found']);

                RedBillerLogger::error('[REVENUE-SWEEP] Aborted: No valid source account string found.', [
                    'transaction_id' => $row->id,
                    'user_id'        => $user->id,
                ]);

                return ['success' => false, 'message' => 'Source account not found'];
            }

            # 3. Use immutable, stable reference tied to primary key for idempotency
            $reference = 'BET_REV-' . $row->getKey();

            $data = [
                'sub_account_number' => $accountNumber,
                'reference'          => $reference,
                'narration'          => "Betting Revenue Sweep - Txn #" . $row->getKey(),
                'service_type'       => 'betting_fund',
                'source'             => 'betting',
            ];

            // Execute the revenue sweep transfer to SafeHaven
            $result = $this->safeHavenSweep->executeTransfer($fee, $data, $user, $row);
            if (empty($result['success'])) {
                return $result;
            }

            RedBillerLogger::log('[REVENUE-SWEEP] Successfully swept betting revenue via SafeHaven.', [
                'transaction_id' => $row->id,
                'user_id'        => $user->id,
                'amount'         => $fee,
                'reference'      => $reference,
            ]);

            return ['success' => true, 'message' => 'Revenue swept successfully'];

        } catch (Throwable $e) {
            RedBillerLogger::error('[REVENUE-SWEEP] Betting sweep execution failed: ' . $e->getMessage(), [
                'transaction_id' => $transaction->id,
            ]);

            return ['success' => false, 'message' => 'Betting revenue sweep failed: ' . $e->getMessage()];
        }
    }

    private function normalizeAmount($value, int $scale): string
    {
        if (is_float($value)) {
            $value = sprintf('%.' . $scale . 'F', $value);
        }

        $value = trim((string) $value);

        if (!is_numeric($value) || stripos($value, 'e') !== false) {
            return bcadd('0', '0', $scale);
        }

        return bcadd($value, '0', $scale);
    }
}
