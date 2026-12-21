<?php

namespace App\Notifications;

use App\Models\Settings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TierThreeUpgradeNotifcation extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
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
        $subject = $isReview
            ? 'Your Tier 3 upgrade is under review ⏳'
            : 'Congratulations! Your Account is now Tier 3 🎉';

        return (new MailMessage)
            ->subject($subject)
            ->greeting("Hello {$notifiable->first_name},")
            ->view($view, [
                'user' => $notifiable,
                'tier' => 'Tier 3',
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
                'message' => 'Your Tier 3 upgrade request has been submitted and is currently under review by our banking partner.',
            ];
        }

        return [
            'title' => 'Account Upgraded',
            'message' => 'Congratulations! Your account has been successfully upgraded to Tier 3.',
        ];
    }
}
