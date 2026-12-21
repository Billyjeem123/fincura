<?php

namespace App\Notifications;

use App\Helpers\BillLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\AndroidConfig;
use NotificationChannels\Fcm\Resources\AndroidNotification;
use NotificationChannels\Fcm\Resources\AndroidMessagePriority;
use NotificationChannels\Fcm\Resources\ApnsConfig;


class PushNotification extends Notification
{
    use Queueable;

    public $title;
    public $message;
    public $imageUrl;
    public $actionUrl;
    public $category;
    public $priority;

    /**
     * Create a new notification instance.
     */
    public function __construct($title, $message, $options = [])
    {
        $this->title = $title;
        $this->message = $message;

        // Only set image if explicitly provided
        $this->imageUrl = $options['image'] ?? null;
        $this->actionUrl = $options['action_url'] ?? null;
        $this->category = $options['category'] ?? 'general';
        $this->priority = 'high';
    }

    /**
     * Get the notification's delivery channels.
     */
    public function via(object $notifiable): array
    {
        return [FcmChannel::class];
    }

    /**
     * Build FCM message with optimized image handling
     *
     */


    public function toFcm($notifiable)
    {
        $notification = \NotificationChannels\Fcm\Resources\Notification::create()
            ->setTitle($this->title)
            ->setBody($this->message);
        BillLogger::log( 'sending notification to user: ' . $notifiable->id);

        // Only add image if provided and small notification doesn't need it
        // Comment out to prevent large image display
        // if ($this->imageUrl) {
        //     $notification->setImage($this->imageUrl);
        // }

        // Omit 'title' and 'body' from data payload so Flutter/mobile foreground & background
        // handlers do not display a second duplicate notification alongside the OS notification.
        $message = FcmMessage::create()
            ->setNotification($notification)
            ->setData([
                'click_action' => $this->actionUrl ?? 'FLUTTER_NOTIFICATION_CLICK',
                'category' => $this->category,
                'sound' => 'default',
            ]);

        // Android-specific configuration
        $androidNotification = AndroidNotification::create()
            ->setTitle($this->title)
            ->setBody($this->message)
            ->setIcon('ic_notification')
            ->setColor('#FF6B35')
            ->setSound('default')
            ->setTag($this->category)
            ->setChannelId($this->getChannelId())
            ->setClickAction($this->actionUrl ?? 'FLUTTER_NOTIFICATION_CLICK');

        // Use small icon instead of large image for transaction notifications
        // Only add large image if explicitly needed
        if ($this->imageUrl && $this->shouldShowLargeImage()) {
            $androidNotification->setImage($this->imageUrl);
        }

        $message->setAndroid(
            AndroidConfig::create()
                ->setPriority($this->getAndroidPriority())
                ->setNotification($androidNotification)
                ->setCollapseKey($this->category)
        );

        // iOS-specific configuration
        if (class_exists(ApnsConfig::class)) {
            $apsPayload = [
                'aps' => [
                    'alert' => [
                        'title' => $this->title,
                        'body' => $this->message,
                    ],
                    'badge' => 1,
                    'sound' => 'default',
                    'category' => $this->category,
                ],
                'click_action' => $this->actionUrl,
            ];

            // Only add image to iOS if provided
            if ($this->imageUrl && $this->shouldShowLargeImage()) {
                $apsPayload['image_url'] = $this->imageUrl;
            }

            $message->setApns(
                ApnsConfig::create()
                    ->setHeaders([
                        'apns-priority' => $this->priority === 'high' ? '10' : '5',
                    ])
                    ->setPayload($apsPayload)
            );
        }

        return $message;
    }

    /**
     * Determine if large image should be shown
     */
    private function shouldShowLargeImage(): bool
    {
        // Don't show large images for transaction notifications
        $noImageCategories = ['general', 'transaction', 'payment'];
        return !in_array($this->category, $noImageCategories);
    }

    /**
     * Get Android priority
     */
    private function getAndroidPriority(): AndroidMessagePriority
    {
        return $this->priority === 'high'
            ? AndroidMessagePriority::HIGH
            : AndroidMessagePriority::NORMAL;
    }

    /**
     * Get notification channel ID based on category
     */
    private function getChannelId(): string
    {
        $channels = [
            'general' => 'general_notifications',
            'transaction' => 'transaction_notifications',
            'payment' => 'transaction_notifications',
        ];

        return $channels[$this->category] ?? 'general_notifications';
    }
}
