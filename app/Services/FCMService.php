<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Throwable;

class FCMService
{
    private const MULTICAST_CHUNK_SIZE = 500;

    protected ?Messaging $messaging = null;

    /**
     * CRITICAL: Zero constructor parameters so Laravel's container NEVER auto-injects
     * kreait/laravel-firebase's static Messaging binding (which reads FIREBASE_CREDENTIALS).
     */
    public function __construct()
    {
    }

    /**
     * Strictly for unit/feature tests to inject a mocked Messaging instance.
     */
    public function setMessaging(Messaging $messaging): self
    {
        $this->messaging = $messaging;
        return $this;
    }

    /**
     * Lazily resolve Firebase Messaging using dynamic encrypted credentials.
     */
    protected function messaging(): ?Messaging
    {
        if ($this->messaging !== null) {
            return $this->messaging;
        }

        $credentials = app(FirebaseCredentialsService::class)->resolveServiceAccount();
        if ($credentials === null) {
            Log::warning('[FCM] Firebase credentials are not configured; skipping push delivery.');
            return null;
        }

        $this->messaging = (new Factory())
            ->withServiceAccount($credentials)
            ->createMessaging();

        return $this->messaging;
    }

    /**
     * Send a push notification to a User model, automatically clearing stale tokens.
     */
    public function sendToUser(
        User $user,
        string $title,
        string $body,
        array $data = [],
        array $options = []
    ): array {
        $token = trim((string) ($user->device_token ?? ''));
        if ($token === '') {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'User has no registered device_token.',
            ];
        }

        $messaging = $this->messaging();
        if (!$messaging) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Firebase credentials are not configured.',
            ];
        }

        $message = $this->buildMessage($title, $body, $data, $options)
            ->toToken($token);

        try {
            $messaging->send($message);
            return [
                'success' => true,
                'message' => 'Notification sent successfully.',
            ];
        } catch (NotFound $e) {
            $this->clearStaleUserToken($user, 'NotFound: ' . $e->getMessage());
            return [
                'success'       => false,
                'token_cleared' => true,
                'message'       => $e->getMessage(),
            ];
        } catch (InvalidMessage $e) {
            if ($this->isUnregisteredTokenError($e->getMessage())) {
                $this->clearStaleUserToken($user, 'InvalidMessage: ' . $e->getMessage());
                return [
                    'success'       => false,
                    'token_cleared' => true,
                    'message'       => $e->getMessage(),
                ];
            }

            Log::error('[FCM] InvalidMessage for user #' . $user->id . ': ' . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        } catch (Throwable $e) {
            Log::error('[FCM] Send failed for user #' . $user->id . ': ' . $e->getMessage());
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Send a push notification to a single device token.
     */
    public function sendToDevice(
        string $deviceToken,
        string $title,
        string $body,
        array $data = [],
        array $options = []
    ): array {
        $deviceToken = trim($deviceToken);
        if ($deviceToken === '') {
            return ['success' => false, 'skipped' => true, 'message' => 'Empty device token.'];
        }

        $messaging = $this->messaging();
        if (!$messaging) {
            return ['success' => false, 'skipped' => true, 'message' => 'Firebase credentials are not configured.'];
        }

        $message = $this->buildMessage($title, $body, $data, $options)
            ->toToken($deviceToken);

        try {
            $messaging->send($message);
            return ['success' => true, 'message' => 'Notification sent successfully.'];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Send multicast push notifications in chunks of 500 (FCM v1 limit).
     */
    public function sendToMultipleDevices(
        array $deviceTokens,
        string $title,
        string $body,
        array $data = [],
        array $options = []
    ): array {
        $tokens = array_values(array_unique(array_filter(array_map(
            fn ($t) => trim((string) $t),
            $deviceTokens
        ))));

        if (empty($tokens)) {
            return [
                'success'        => true,
                'success_count'  => 0,
                'failure_count'  => 0,
                'invalid_tokens' => [],
            ];
        }

        $messaging = $this->messaging();
        if (!$messaging) {
            return [
                'success'        => false,
                'success_count'  => 0,
                'failure_count'  => count($tokens),
                'invalid_tokens' => [],
                'message'        => 'Firebase credentials are not configured.',
            ];
        }

        $message = $this->buildMessage($title, $body, $data, $options);
        $successCount = 0;
        $failureCount = 0;
        $invalidTokens = [];

        foreach (array_chunk($tokens, self::MULTICAST_CHUNK_SIZE) as $batch) {
            try {
                $report = $messaging->sendMulticast($message, $batch);
                $successCount += $report->successes()->count();
                $failureCount += $report->failures()->count();

                $invalidTokens = array_merge(
                    $invalidTokens,
                    $report->unknownTokens(),
                    $report->invalidTokens()
                );
            } catch (Throwable $e) {
                Log::error('[FCM] Multicast batch failed: ' . $e->getMessage());
                $failureCount += count($batch);
            }
        }

        return [
            'success'        => $successCount > 0 || $failureCount === 0,
            'success_count'  => $successCount,
            'failure_count'  => $failureCount,
            'invalid_tokens' => array_values(array_unique($invalidTokens)),
        ];
    }

    public function sendToTopic(string $topic, string $title, string $body, array $data = [], array $options = []): array
    {
        $messaging = $this->messaging();
        if (!$messaging) {
            return ['success' => false, 'message' => 'Firebase credentials are not configured.'];
        }

        $message = $this->buildMessage($title, $body, $data, $options)
            ->toTopic($topic);

        try {
            $messaging->send($message);
            return ['success' => true, 'message' => 'Topic notification sent successfully.'];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function subscribeToTopic(string $deviceToken, string $topic): array
    {
        $messaging = $this->messaging();
        if (!$messaging) {
            return ['success' => false, 'message' => 'Firebase credentials are not configured.'];
        }

        try {
            // kreait/firebase-php expects ($topic, $registrationTokenOrTokens)
            $messaging->subscribeToTopic($topic, [$deviceToken]);
            return ['success' => true, 'message' => "Device subscribed to {$topic}"];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function unsubscribeFromTopic(string $deviceToken, string $topic): array
    {
        $messaging = $this->messaging();
        if (!$messaging) {
            return ['success' => false, 'message' => 'Firebase credentials are not configured.'];
        }

        try {
            // kreait/firebase-php expects ($topic, $registrationTokenOrTokens)
            $messaging->unsubscribeFromTopic($topic, [$deviceToken]);
            return ['success' => true, 'message' => "Device unsubscribed from {$topic}"];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function subscribeMultipleToTopic(array $deviceTokens, string $topic): array
    {
        $messaging = $this->messaging();
        if (!$messaging) {
            return ['success' => false, 'message' => 'Firebase credentials are not configured.'];
        }

        try {
            $messaging->subscribeToTopic($topic, $deviceTokens);
            return ['success' => true, 'message' => count($deviceTokens) . " devices subscribed to {$topic}"];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Build a hardened CloudMessage with stringified data, AndroidConfig, and ApnsConfig.
     */
    private function buildMessage(string $title, string $body, array $data = [], array $options = []): CloudMessage
    {
        $category = (string) ($options['category'] ?? 'general');
        $channelId = $this->resolveChannelId($category);
        $clickAction = (string) ($options['action_url'] ?? 'FLUTTER_NOTIFICATION_CLICK');

        $stringifiedData = $this->stringifyData(array_merge([
            'click_action' => $clickAction,
            'category'     => $category,
            'sound'        => 'default',
        ], $data));

        $androidConfig = AndroidConfig::fromArray([
            'priority'     => 'high',
            'notification' => [
                'channel_id'   => $channelId,
                'sound'        => 'default',
                'click_action' => $clickAction,
            ],
        ]);

        $apnsConfig = ApnsConfig::fromArray([
            'headers' => [
                'apns-priority' => '10',
            ],
            'payload' => [
                'aps' => [
                    'sound' => 'default',
                    'badge' => 1,
                ],
            ],
        ]);

        return CloudMessage::new()
            ->withNotification(Notification::create($title, $body))
            ->withData($stringifiedData)
            ->withAndroidConfig($androidConfig)
            ->withApnsConfig($apnsConfig);
    }

    /**
     * FCM v1 strictly requires every value in `data` to be a string.
     */
    private function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $k = (string) $key;
            if (is_bool($value)) {
                $out[$k] = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $out[$k] = '';
            } elseif (is_scalar($value)) {
                $out[$k] = (string) $value;
            } else {
                $out[$k] = (string) json_encode($value);
            }
        }
        return $out;
    }

    private function resolveChannelId(string $category): string
    {
        return match ($category) {
            'transaction', 'payment' => 'transaction_notifications',
            default => 'general_notifications',
        };
    }

    private function isUnregisteredTokenError(string $message): bool
    {
        $lower = strtolower($message);
        return str_contains($lower, 'not a valid fcm registration token')
            || str_contains($lower, 'unregistered')
            || str_contains($lower, 'requested entity was not found')
            || str_contains($lower, 'registration-token-not-registered');
    }

    private function clearStaleUserToken(User $user, string $reason): void
    {
        try {
            User::whereKey($user->id)->update(['device_token' => null]);
            $user->device_token = null;
            Log::info("[FCM] Cleared stale device_token for user #{$user->id} ({$reason}).");
        } catch (Throwable $e) {
            Log::error("[FCM] Failed clearing stale token for user #{$user->id}: " . $e->getMessage());
        }
    }
}
