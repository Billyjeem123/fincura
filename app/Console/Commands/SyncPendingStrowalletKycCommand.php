<?php
namespace App\Console\Commands;

use App\Helpers\VirtualLogger;
use App\Notifications\StrowalletKycApprovedNotification;
use Illuminate\Console\Command;
use App\Models\VirtualCard;
use App\Services\StrollWalletService;
use App\Notifications\StrowalletKycRejectedNotification;

class SyncPendingStrowalletKycCommand extends Command
{
    protected $signature = 'strowallet:sync-pending-kyc';

    protected $description = 'Fetch and resolve status for pending Strowallet virtual card KYC records';

    public function handle(StrollWalletService $strowalletService): int
    {
        $this->info('🚀 Starting pending Strowallet KYC status check...');

        $dispatchedCount = 0;

        VirtualCard::query()
            ->where('provider', 'strowallet')
            ->where('card_status', 'pending')
//            ->where('created_at', '<=', now()->subMinutes(2))
            ->chunkById(100, function ($pendingCards) use (&$dispatchedCount, $strowalletService) {

                $totalInChunk = $pendingCards->count();
                $this->line("🔍 Found {$totalInChunk} pending Strowallet card(s) in current batch.");

                foreach ($pendingCards as $index => $card) {

                    $delayInSeconds = (int) floor($index * 0.2);

                    // Output dispatch status to terminal
                    $this->comment("  -> Dispatching Job for Card ID #{$card->id} (Email: {$card->email}) [Delay: {$delayInSeconds}s]");

                    dispatch(function () use ($card, $strowalletService) {

                        if ($card->card_status !== 'pending') {
                            return;
                        }

                        $email = $card->email;

                        if (empty($email)) {
                            VirtualLogger::log("[STROWALLET-KYC-SYNC] Skipping VirtualCard ID #{$card->id}: Missing email.");
                            return;
                        }

                        // 1. Fetch live status
                        $statusDetails = $strowalletService->checkStrowalletKycStatus($email);
                        $newStatus     = strtolower($statusDetails['status'] ?? 'pending');

                        VirtualLogger::log("[STROWALLET-KYC-SYNC] VirtualCard ID #{$card->id} (Email: {$email}) status: {$newStatus}");

                        if ($newStatus === 'unknown' || $newStatus === 'pending') {
                            VirtualLogger::log("[STROWALLET-KYC-SYNC] Card ID #{$card->id} (Email: {$email}) is still pending on provider side.");
                            return;
                        }

                        $currentApiResponse = is_array($card->api_response)
                            ? $card->api_response
                            : (json_decode($card->api_response ?? '[]', true) ?? []);

                        // 2. Handle Rejection / Failure
                        if (in_array($newStatus, ['rejected', 'failed'])) {
                            $failureReason    = $statusDetails['failure_reason'] ?? 'Verification rejected by provider.';
                            $verificationLink = $statusDetails['verification_link'] ?? null;
                            $expiresAt        = $statusDetails['expires_at'] ?? null;

                            $updatedPayload = array_merge($currentApiResponse, [
                                'kyc_status'          => 'rejected',
                                'failure_reason'      => $failureReason,
                                'verification_link'   => $verificationLink,
                                'expires_at'          => $expiresAt,
                                'kyc_sync_updated_at' => now()->toDateTimeString(),
                                'last_status_details' => $statusDetails['raw'] ?? [],
                            ]);

                            $updateData = [
                                'card_status'  => 'rejected',
                                'status'       => 'rejected',
                                'api_response' => $updatedPayload,
                            ];

                            if (!empty($statusDetails['customer_id'])) {
                                $updateData['customer_id'] = $statusDetails['customer_id'];
                            }

                            $card->update($updateData);

                            // Dispatch notification
                            $user = $card->user;
                            if ($user) {
                                $user->notify(new StrowalletKycRejectedNotification(
                                    $failureReason,
                                    $verificationLink
                                ));
                            }

                            VirtualLogger::log("[STROWALLET-KYC-SYNC] Updated VirtualCard ID #{$card->id} to REJECTED and notified user.");
                            return;
                        }

                        // 3. Handle Approval
                        if (in_array($newStatus, ['approved', 'completed', 'active'])) {
                            $updatedPayload = array_merge($currentApiResponse, [
                                'kyc_status'          => 'approved',
                                'kyc_approved_at'     => now()->toDateTimeString(),
                                'last_status_details' => $statusDetails['raw'] ?? [],
                            ]);

                            $updateData = [
                                'card_status'  => 'approved',
                                'status'       => 'active',
                                'api_response' => $updatedPayload,
                            ];

                            if (!empty($statusDetails['customer_id'])) {
                                $updateData['customer_id'] = $statusDetails['customer_id'];
                            }

                            $card->update($updateData);

                            $user = $card->user;

                            if ($user) {
                                VirtualLogger::log("[STROWALLET-KYC-SYNC] User ID #{$user->id} notified of KYC approval.");
                                $user->notify(new StrowalletKycApprovedNotification());
                            }

                            VirtualLogger::log("[STROWALLET-KYC-SYNC] Updated VirtualCard ID #{$card->id} to APPROVED.");
                        }

                    })->delay(now()->addSeconds($delayInSeconds));

                    $dispatchedCount++;
                }
            });

        if ($dispatchedCount === 0) {
            $this->warn('⚠️ No pending Strowallet KYC cards found to sync.');
        } else {
            $this->info("✅ Successfully dispatched {$dispatchedCount} pending verification task(s).");
        }

        VirtualLogger::log("[STROWALLET-KYC-SYNC] Cron dispatched {$dispatchedCount} pending verification tasks.");

        return Command::SUCCESS;
    }
}
