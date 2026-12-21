<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UsdtWalletCredited extends Notification implements ShouldQueue
{
    use Queueable;
    private array $data;

    /**
     * Create a new notification instance.
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('USDT Wallet Credited - ' . config('app.name'))
            ->view('email.usdt-wallet-credited', [
                'user' => $notifiable,
                'amount' => $this->data['amount'],
                'oldBalance' => $this->data['old_balance'],
                'newBalance' => $this->data['new_balance'],
                'currency' => $this->data['currency'],
            ]);
    }

    /**
     * Get the array representation of the notification (for database storage).
     *
     * @return array<string, mixed>
     */
    public function toArray($notifiable): array
    {
        return [
            'type' => 'usdt_wallet_credited',
            'title' => 'USDT Wallet Credited',
            'message' => "Your wallet has been credited with {$this->data['amount']} USDT",
            'amount' => $this->data['amount'],
            'old_balance' => $this->data['old_balance'],
            'new_balance' => $this->data['new_balance'],
            'currency' => $this->data['currency'],
            'timestamp' => now()->toISOString(),
        ];
    }

}
