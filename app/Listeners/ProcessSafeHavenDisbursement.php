<?php
declare(strict_types=1);

namespace App\Listeners;

use App\Events\UserNgnDisbursementRequested;
use App\Helpers\VirtualLogger;
use App\Models\Settings;
use App\Services\SafeHavenDisbursementService;
use Throwable;

class ProcessSafeHavenDisbursement
{
    public function __construct(
        private readonly SafeHavenDisbursementService $disbursementService
    ) {}

    public function handle(UserNgnDisbursementRequested $event): void
    {
        try {
            $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
            if ($shouldAutoSweep) {
                $event->transaction->update(['disbursement_status' => 'skipped']);
                VirtualLogger::log('[DISBURSE-LISTENER] Auto-sweep is enabled. Skipping SafeHaven user disbursement.', [
                    'user_id'        => $event->user->id,
                    'transaction_id' => $event->transaction->id,
                ]);
                return;
            }

            $preferredProvider = Settings::get('preferred_provider');
            if ($preferredProvider !== 'safehaven') {
                $event->transaction->update(['disbursement_status' => 'skipped']);
                VirtualLogger::log('[DISBURSE-LISTENER] Skipped: preferred provider is not safehaven.', [
                    'preferred_provider' => $preferredProvider,
                    'transaction_id'     => $event->transaction->id,
                ]);
                return;
            }

            VirtualLogger::log('[DISBURSE-LISTENER] Handling outbound SafeHaven disbursement event', [
                'user_id'        => $event->user->id,
                'transaction_id' => $event->transaction->id,
                'amount'         => $event->amount,
                'service_type'   => $event->serviceType,
            ]);

            $result = $this->disbursementService->disburse([
                'transaction_id' => $event->transaction->id,
                'service_type'   => $event->serviceType,
                'narration'      => $event->narration,
            ], $event->amount);

            VirtualLogger::log('[DISBURSE-LISTENER] SafeHaven disbursement result', [
                'transaction_id' => $event->transaction->id,
                'result'         => $result,
            ]);
        } catch (Throwable $e) {
            VirtualLogger::error('[DISBURSE-LISTENER-FAILED] Disbursement execution error', [
                'transaction_id' => $event->transaction->id,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    public function failed(UserNgnDisbursementRequested $event, Throwable $exception): void
    {
        VirtualLogger::error('[DISBURSE-LISTENER-FAILED] Listener crashed', [
            'transaction_id' => $event->transaction->id,
            'error'          => $exception->getMessage(),
        ]);
    }
}
