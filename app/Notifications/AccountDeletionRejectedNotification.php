<?php

namespace App\Notifications;

use App\Models\AccountDeletionRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountDeletionRejectedNotification extends Notification
{
    use Queueable;

    protected $deletionRequest;

    /**
     * Create a new notification instance.
     */
    public function __construct(AccountDeletionRequest $deletionRequest)
    {
        $this->deletionRequest = $deletionRequest;
    }

    /**
     * Get the notification's delivery channels.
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
            ->subject('Update on Your Account Deletion Request')
            ->view('email.account_delete_rejection_update', [
                'user' => $notifiable,
                'deletionRequest' => $this->deletionRequest,
            ]);
    }




    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Update on Your Account Deletion Request',
            'message' => 'Your account deletion request has been rejected',
        ];
    }
}
