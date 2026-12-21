<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class KycPendingNotification extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    protected $user;
    protected $tier;
    protected $status;
    protected  $reason;

    public function __construct(User $user, string $status, string $tier, string $reason)
    {
        $this->user = $user;
        $this->tier = $tier;
        $this->status = $status;
        $this->reason = $reason;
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
    public function toMail(object $notifiable): MailMessage
    {

        return (new MailMessage)
            ->subject('Account Upgrade Notification')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.account_upgraded_pending', [
                'user' => ($this->user),
                'tier' =>  $this->tier,
                'reason' =>  $this->reason,
            ]);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Verification In Progress',
            'message' => "Your {$this->getTierDisplay()} verification is being reviewed. We'll notify you once it's complete.",
        ];
    }


    private function getTierDisplay()
    {
        return ucfirst(str_replace('_', ' ', $this->tier));
    }

}
