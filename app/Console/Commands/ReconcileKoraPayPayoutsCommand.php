<?php

namespace App\Console\Commands;

use App\Events\PushNotificationEvent;
use App\Helpers\Utility;
use App\Models\KoraPayTransaction;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\KoraPayPayoutFailed;
use App\Notifications\KoraPayTransferSuccessful;
use App\Services\KoraPayService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReconcileKoraPayPayoutsCommand extends Command
{
    protected $signature = 'korapay:reconcile-payouts {--limit=50 : Maximum processing payouts to query per run}';
    protected $description = 'Reconcile KoraPay payouts stuck in processing state via KoraPay Verify Payout API.';

    public function handle(KoraPayService $koraPayService): int
    {
        if (empty(config('services.korapay.secret_key'))) {
            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));

        $pending = KoraPayTransaction::where('type', 'payout')
            ->where('status', 'processing')
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($pending as $tx) {
            try {
                $verified = $koraPayService->verifyPayout($tx->reference);
                if (!$verified['status']) {
                    continue;
                }

                $remoteStatus = strtolower((string) ($verified['data']['status'] ?? ''));
                if (!in_array($remoteStatus, ['success', 'failed'], true)) {
                    continue;
                }

                $notifiableUserId = null;
                $amount = number_format((float) $tx->amount, 2, '.', '');
                $recipient = $tx->account_name ?: ($tx->account_number ?: 'recipient');

                DB::transaction(function () use ($tx, $remoteStatus, &$notifiableUserId, $amount) {
                    $lockedTx = KoraPayTransaction::whereKey($tx->id)->lockForUpdate()->first();
                    if (!$lockedTx || $lockedTx->status !== 'processing') {
                        return;
                    }

                    $lockedTx->status = $remoteStatus;
                    $lockedTx->save();
                    $notifiableUserId = $lockedTx->user_id;

                    if ($remoteStatus === 'success') {
                        TransactionLog::where('transaction_reference', $lockedTx->reference)
                            ->update(['status' => 'successful']);
                        return;
                    }

                    if ($remoteStatus === 'failed' && $lockedTx->user_id) {
                        $originalLog = TransactionLog::where('transaction_reference', $lockedTx->reference)
                            ->lockForUpdate()
                            ->first();
                        if ($originalLog) {
                            $originalLog->update(['status' => 'failed']);
                        }

                        $wallet = Wallet::where('user_id', $lockedTx->user_id)->lockForUpdate()->first();
                        if ($wallet && !TransactionLog::where('transaction_reference', 'payout_refund:' . $lockedTx->reference)->exists()) {
                            $refundBefore = number_format((float) $wallet->amount, 2, '.', '');
                            $refundAfter = bcadd($refundBefore, $amount, 2);
                            $wallet->amount = $refundAfter;
                            $wallet->save();

                            TransactionLog::create([
                                'user_id'               => $lockedTx->user_id,
                                'wallet_id'             => $wallet->id,
                                'type'                  => 'credit',
                                'category'              => 'refund',
                                'service_type'          => 'payout_refund',
                                'image'                 => method_exists(Utility::class, 'getAppLogo') ? Utility::getAppLogo() : null,
                                'amount'                => $amount,
                                'amount_before'         => $refundBefore,
                                'amount_after'          => $refundAfter,
                                'status'                => 'successful',
                                'provider'              => 'korapay',
                                'channel'               => 'internal',
                                'currency'              => 'NGN',
                                'transaction_reference' => 'payout_refund:' . $lockedTx->reference,
                                'description'           => 'Payout refund',
                                'payload'               => json_encode([
                                    'source'                  => 'korapay_reconcile_command',
                                    'original_transaction_id' => $originalLog?->id,
                                ]),
                            ]);
                        }
                    }
                });

                if ($notifiableUserId) {
                    $user = User::find($notifiableUserId);
                    $txLog = TransactionLog::where('transaction_reference', $tx->reference)->first();
                    if ($user) {
                        if ($remoteStatus === 'success') {
                            event(new PushNotificationEvent(
                                $user,
                                'Transfer Successful',
                                "Your transfer of ₦" . number_format((float) $amount, 2) . " to {$recipient} was successful.",
                                ['category' => 'transaction', 'type' => 'bank_transfer', 'status' => 'successful', 'reference' => $tx->reference]
                            ));
                            if ($txLog) {
                                $user->notify(new KoraPayTransferSuccessful($txLog, ['recipient' => $recipient]));
                            }
                        } else {
                            event(new PushNotificationEvent(
                                $user,
                                'Transfer Failed & Refunded',
                                "Your transfer of ₦" . number_format((float) $amount, 2) . " to {$recipient} failed and has been refunded to your wallet.",
                                ['category' => 'transaction', 'type' => 'bank_transfer', 'status' => 'failed', 'reference' => $tx->reference]
                            ));
                            if ($txLog) {
                                $user->notify(new KoraPayPayoutFailed($txLog, ['recipient' => $recipient]));
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::channel('korapay')->error('KoraPay payout reconciliation failed', [
                    'reference' => $tx->reference,
                    'error'     => $e->getMessage(),
                ]);
            }
        }

        return self::SUCCESS;
    }
}
