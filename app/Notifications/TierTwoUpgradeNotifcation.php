<?php

namespace App\Notifications;

use App\Models\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TierTwoUpgradeNotifcation extends Notification
{
    use Queueable;

    private  $user;

    /**
     * Create a new notification instance.
     */
    public function __construct( $user)
    {
         $this->user = $user;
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
        $provider = Settings::get('preferred_provider');

        $isReview = ($provider === '9psb');

        $view = $isReview ? 'email.account_upgraded_9psb' : 'email.account_upgraded';
        $subject = $isReview ? 'Your Tier 2 upgrade is under review ⏳' : 'Your Account has been Upgraded! 🎉';

        return (new MailMessage)
            ->subject($subject)
            ->greeting("Hello {$notifiable->first_name},")
            ->view($view, [
                'user' => $notifiable,
                'tier' => 'Tier 2',
            ]);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $provider = Settings::get('preferred_provider');

        if ($provider === '9psb') {
            return [
                'title' => 'Upgrade Under Review',
                'message' => 'Your Tier 2 upgrade request is now being reviewed by our banking partner. We will notify you once active.',
            ];
        }

        return [
            'title' => 'Account Upgraded',
            'message' => 'Congratulations! Your account has been successfully upgraded to Tier 2.',
        ];
    }
}
