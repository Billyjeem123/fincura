<?php


namespace App\Jobs;

use App\Helpers\KycLogger;
use App\Models\Admin;
use App\Models\User;
use App\Services\NinePaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class Check9PSBUpgradeStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;# Retry up to 5 times
    public $backoff = [10, 30, 60, 120, 300];# Wait 10s, 30s, 1m, 2m, 5m between retries

    protected $userId;
    protected $accountNumber;
    protected $tier;

    public function __construct($userId, $accountNumber, $tier)
    {
        $this->userId = $userId;
        $this->accountNumber = $accountNumber;
        $this->tier = $tier;
    }

    public function handle(): void
    {
        try {
            $user = User::find($this->userId);

            if (!$user) {
                KycLogger::log("User not found for 9PSB  {{$this->tier}} status check", [
                    'user_id' => $this->userId
                ]);
                return;
            }

            $paymentService = new NinePaymentService();
            $statusCheck = $paymentService->checkUpgradeStatus($this->accountNumber);

            KycLogger::log("9PSB {{$this->tier}} upgrade status checked", [
                'user_id' => $user->id,
                'account_number' => $this->accountNumber,
                'status_response' => $statusCheck
            ]);

            if ($statusCheck['success']) {
                $status = $statusCheck['status'] ?? null;

                if ($status === 'Successful') {
                    KycLogger::log("9PSB {{$this->tier}} upgrade approved", [
                        'user_id' => $user->id,
                        'account_number' => $this->accountNumber
                    ]);

                } elseif ($status === 'Pending') {
                    KycLogger::log("9PSB {{$this->tier}} upgrade still pending, will retry", [
                        'user_id' => $user->id,
                        'attempt' => $this->attempts()
                    ]);

                    throw new \Exception("9PSB upgrade still pending");

                } else {
                    KycLogger::log("9PSB {{$this->tier}} upgrade failed/declined", [
                        'user_id' => $user->id,
                        'status' => $status,
                        'message' => $statusCheck['message'] ?? null
                    ]);

                   # Notify Admins of the failure
                    $admins = Admin::getSuperAdmin();
                    foreach ($admins as $admin) {
                        $admin->notify(new \App\Notifications\AdminWalletUpgradeFailedNotification(
                            $user,
                            $this->accountNumber,
                            $statusCheck['message'] ?? $status
                        ));
                    }
                }
            } else {
               # The API request itself failed (e.g., 500 error or timeout)
                throw new \Exception("API connection failure: " . json_encode($statusCheck));
            }

        } catch (\Exception $e) {
           # Log the actual exception error
            KycLogger::log("Exception in 9PSB status check handle", [
                'user_id' => $this->userId,
                'error' => $e->getMessage()
            ]);

           # Re-throw the exception so the Laravel Queue knows to retry based on your $backoff settings
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        KycLogger::log("9PSB status check job failed after all retries", [
            'user_id' => $this->userId,
            'account_number' => $this->accountNumber,
            'error' => $exception->getMessage()
        ]);

       # Notify admin or flag for manual review
    }
}
