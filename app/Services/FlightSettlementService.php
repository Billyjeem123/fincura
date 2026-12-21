<?php

namespace App\Services;

use App\Helpers\FlightLogger;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;

class FlightSettlementService
{
    public function __construct(
        protected SafeHavenRevenueSweepService $safeHavenSweep
    ) {}

    /**
     * Sweeps collected Flight revenue (`amount + charges`) from sub-wallets
     * to the SafeHaven corporate revenue account.
     *
     * @throws \Exception
     */
    public function dispatchFlightRevenueToSafeHaven(
        float|string $amount,
        User $user,
        TransactionLog $transaction
    ): array {
        $preferredProvider = Settings::get('preferred_provider');
        $shouldAutoSweep   = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);

        if ($shouldAutoSweep) {
            $transaction->update(['fee_sweep_status' => 'skipped_auto_sweep']);

            FlightLogger::log('[REVENUE-SWEEP] Auto-sweep is enabled. Skipping manual sweep.', [
                'transaction_id' => $transaction->id,
                'user_id'        => $user->id,
            ]);

            return ['success' => true, 'status' => 'skipped_auto_sweep', 'message' => 'Skipped: handled by auto-sweep'];
        }

        if ($preferredProvider === 'safehaven') {
            $accountsRelation = $user->provider_virtual_accounts();

            $accountNumber = $accountsRelation
                ->where('provider', 'safehaven')
                ->whereNotNull('account_number')
                ->value('account_number');

            if (!$accountNumber) {
                FlightLogger::error('[REVENUE-SWEEP] Aborted: No valid SafeHaven source account found.', [
                    'transaction_id' => $transaction->id,
                    'user_id'        => $user->id,
                ]);

                return ['success' => false, 'status' => 'failed', 'message' => 'Source account not found'];
            }

            $data = [
                'service_type'       => 'flight',
                'sub_account_number' => $accountNumber,
                'reference'          => "FLIGHT_REV_{$transaction->id}",
                'reference_prefix'   => 'FLSWEEP',
                'source'             => 'flight_revenue_sweep',
                'narration'          => "Flight Revenue Sweep - TX #{$transaction->id}",
            ];

          #  Execute via unified SafeHaven settlement engine
            $this->safeHavenSweep->executeTransfer($amount, $data, $user, $transaction);

            $freshTx = $transaction->fresh();

            FlightLogger::log('[REVENUE-SWEEP] Flight revenue sweep processed.', [
                'transaction_id' => $transaction->id,
                'user_id'        => $user->id,
                'amount'         => $amount,
                'sweep_status'   => $freshTx?->fee_sweep_status,
                'reference'      => $freshTx?->fee_sweep_reference,
            ]);

            return [
                'success'   => $freshTx?->fee_sweep_status === 'completed',
                'status'    => $freshTx?->fee_sweep_status ?? 'unknown',
                'reference' => $freshTx?->fee_sweep_reference,
                'message'   => $freshTx?->fee_sweep_status === 'completed'
                    ? 'Revenue swept successfully'
                    : 'Sweep queued for provider reconciliation',
            ];
        }

        FlightLogger::log('[REVENUE-SWEEP] Skipped: Unsupported or mismatched provider.', [
            'preferred_provider' => $preferredProvider,
            'transaction_id'     => $transaction->id,
        ]);

        return ['success' => true, 'status' => 'skipped_provider', 'message' => 'Skipped: Unsupported or mismatched provider'];
    }
}
