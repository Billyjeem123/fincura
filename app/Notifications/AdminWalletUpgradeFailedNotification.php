<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class AdminWalletUpgradeFailedNotification extends Notification
{
    use Queueable;

    protected $user;
    protected $accountNumber;
    protected $errorDetails;

    /**
     * @param $user The customer who failed the upgrade
     * @param $accountNumber 9PSB Account Number
     * @param $errorDetails The error message or status from the API
     */
    public function __construct($user, $accountNumber, $errorDetails)
    {
        $this->user = $user;
        $this->accountNumber = $accountNumber;
        $this->errorDetails = $errorDetails;
    }

    public function via(object $notifiable): array
    {
        // Admins usually prefer database logs and email for failures
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Prepare data for the template
        $customerName = $this->user->first_name . ' ' . $this->user->last_name;
        $accountNumber = $this->accountNumber;
        $errorReason = is_array($this->errorDetails)
            ? ($this->errorDetails['message'] ?? json_encode($this->errorDetails))
            : $this->errorDetails;

        return (new MailMessage)
            ->subject('Urgent: 9PSB Wallet Upgrade Failed')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.admin_wallet_upgrade_failed', [
                'customerName'  => $customerName,
                'accountNumber' => $accountNumber,
                'reason'        => $errorReason,
                'userId'        => $this->user->id,
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => '9PSB Upgrade Failure',
            'user_id' => $this->user->id,
            'user_name' => $this->user->full_name,
            'account_number' => $this->accountNumber,
            'error' => $this->errorDetails,
            'message' => "Wallet upgrade failed for {$this->user->email}"
        ];
    }
}
