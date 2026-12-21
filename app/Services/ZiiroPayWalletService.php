<?php
declare(strict_types=1);

namespace App\Services;

use App\Helpers\VirtualLogger;
use App\Jobs\SendLowBalanceAlertJob;
use App\Models\Settings;
use Illuminate\Support\Facades\Cache;

final class ZiiroPayWalletService
{
    private string $publicKey;

    public function __construct(
        protected StrollWalletService $strowalletService
    ) {
        $this->publicKey = (string) config('services.ziropay.public_key');
    }

    /**
     * Fetch the current USD wallet balance.
     */
    public function getUsdBalance(): array
    {
        $payload = [
            'public_key' => $this->publicKey,
        ];

        return $this->strowalletService->makeApiCall('/wallet/balance/USD/', $payload, 'GET');
    }

    /**
     * Check if the platform has sufficient USD balance and dispatch a queue job if low.
     */

    public function ensureSufficientBalance(float $requiredAmount): array
    {
        $response = $this->getUsdBalance();

        if (!($response['success'] ?? false)) {
            VirtualLogger::log(
                'Failed to fetch USD balance: ' . json_encode($response)
            );

            return [
                'success' => false,
                'message' => 'Unable to process request. Please try again later.',
                'status_code' => $response['status_code'] ?? 500,
            ];
        }

        $currentBalance = (float) ($response['data']['balance'] ?? 0.00);

        $lowBalanceThreshold = (float) Settings::get(
            'low_balance_threshold',
            10.00
        );

        $insufficientBalance = $currentBalance < $requiredAmount;
        $isLowBalance = $currentBalance < $lowBalanceThreshold;

        if ($insufficientBalance || $isLowBalance) {
            // One shared cooldown for low-balance alerts.
            // Change addHours(4) to addMinutes(30) for a 30-minute cooldown.
            $lockKey = 'ziropay_low_balance_alert_cooldown';

            // Cache::add is atomic: it only creates the key if it doesn't exist.
            // Existing keys retain their original expiration time.
            $alertAllowed = Cache::add(
                $lockKey,
                now()->toIso8601String(),
                now()->addHours(4)
            );

            if ($alertAllowed) {
                try {
                    SendLowBalanceAlertJob::dispatch($currentBalance);

                    VirtualLogger::log(
                        "Low balance alert dispatched. Balance: {$currentBalance}"
                    );
                } catch (\Throwable $e) {
                    // Allow another request to retry if dispatch throws.
                    Cache::forget($lockKey);

                    VirtualLogger::log(
                        'Failed to dispatch low balance alert: ' . $e->getMessage()
                    );
                }
            } else {
                VirtualLogger::log(
                    "Low balance alert suppressed by cooldown. Balance: {$currentBalance}"
                );
            }
        }

        if ($insufficientBalance) {
            VirtualLogger::log(
                "Master wallet too low to complete request. Current: {$currentBalance}, Required: {$requiredAmount}"
            );

            return [
                'success' => false,
                'message' => 'Service not available, try again later',
                'data' => [],
                'status_code' => 404,
            ];
        }

        return [
            'success' => true,
            'balance' => $currentBalance,
        ];
    }

}
