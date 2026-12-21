<?php

namespace App\Notifications;

use App\Models\VirtualAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SafeHavenVirtualAccountProvisionedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly VirtualAccount $virtualAccount)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Virtual Bank Account Number Is Ready')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.safehaven_virtual_account_ready', [
                'user'           => $notifiable,
                'virtualAccount' => $this->virtualAccount,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title'          => 'Virtual Account Ready',
            'message'        => "Your {$this->virtualAccount->bank_name} virtual account ({$this->virtualAccount->account_number}) is now active and ready to receive transfers.",
            'account_number' => $this->virtualAccount->account_number,
            'bank_name'      => $this->virtualAccount->bank_name,
        ];
    }
}
