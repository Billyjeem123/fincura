<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class NINEPsbAccountUpgradeNotification extends Notification implements  ShouldQueue
{
    use Queueable;

    public $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $status = $this->data['status'] ?? 'Declined';
        $isApproved = strtolower($status) === 'approved';
        $tierName = str_replace('_', ' ', ucfirst($this->data['tier'] ?? 'tier_2'));

        return (new MailMessage)
            ->subject("$tierName Upgrade " . ($isApproved ? 'Successful' : 'Declined'))
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.ninepsb_upgrade_notification', [
                'isApproved'     => $isApproved,
                'tierName'       => $tierName,
                'first_name'     => $notifiable->first_name,
                'account_number' => $this->data['account_number'],
                'reason'         => $this->data['message'] ?? 'Document verification failed.',
            ]);
    }

    public function toArray(object $notifiable): array
    {
        $isApproved = strtolower($this->data['status'] ?? '') === 'approved';
        $tierName = str_replace('_', ' ', ucfirst($this->data['tier'] ?? 'tier_2'));

        return [
            'title' => $isApproved ? "$tierName Activated" : "$tierName Declined",
            'message' => $isApproved
                ? "Your account upgrade to $tierName was successful."
                : "Your $tierName upgrade was declined: " . $this->data['message'],
            'data' => [
                'status' => $this->data['status'],
                'tier' => $this->data['tier'],
                'time' => now()->toDateTimeString(),
            ],
        ];
    }
}
