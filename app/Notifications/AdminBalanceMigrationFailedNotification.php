<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AdminBalanceMigrationFailedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly User $user,
        public readonly string $safeHavenAccountNumber,
        public readonly string $amount,
        public readonly string $nombaReference,
        public readonly string $errorReason,
        public readonly bool $isInsufficientFunds = false
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof \Illuminate\Notifications\AnonymousNotifiable) {
            return ['mail'];
        }

        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subject = $this->isInsufficientFunds
            ? 'Urgent: Nomba Account Insufficient Funds for Balance Migration'
            : 'Alert: User Balance Migration Transfer Failed';

        $greetingName = $notifiable instanceof \Illuminate\Notifications\AnonymousNotifiable
            ? 'Admin'
            : ($notifiable->first_name ?? 'Admin');

        return (new MailMessage)
            ->subject($subject)
            ->greeting("Hello {$greetingName},")
            ->view('email.admin_balance_migration_failed', [
                'user'                   => $this->user,
                'safeHavenAccountNumber' => $this->safeHavenAccountNumber,
                'amount'                 => $this->amount,
                'nombaReference'         => $this->nombaReference,
                'errorReason'            => $this->errorReason,
                'isInsufficientFunds'    => $this->isInsufficientFunds,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title'                  => $this->isInsufficientFunds
                ? 'Nomba Insufficient Funds (Migration)'
                : 'Balance Migration Failed',
            'user_id'                => $this->user->id,
            'user_email'             => $this->user->email,
            'safehaven_account'      => $this->safeHavenAccountNumber,
            'amount'                 => $this->amount,
            'nomba_reference'        => $this->nombaReference,
            'error'                  => $this->errorReason,
            'is_insufficient_funds'  => $this->isInsufficientFunds,
            'message'                => "Balance migration of ₦{$this->amount} failed for {$this->user->email}: {$this->errorReason}",
        ];
    }
}
