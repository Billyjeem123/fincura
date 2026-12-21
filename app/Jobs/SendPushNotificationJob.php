<?php

namespace App\Jobs;

use App\Helpers\BillLogger;
use App\Models\User;
use App\Services\FCMService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 30, 60];

    protected User $user;
    protected string $title;
    protected string $message;
    protected array $options;

    public function __construct(User $user, string $title, string $message, array $options = [])
    {
        $this->user = $user;
        $this->title = $title;
        $this->message = $message;
        $this->options = $options;
        $this->afterCommit();
    }

    public function handle(FCMService $fcm): void
    {
        $logId = uniqid('job_');

        try {
            $reference = (string) ($this->options['reference'] ?? ($this->options['data']['reference'] ?? ''));

            // Deterministic hash keyed by user_id + title + message + reference
            $hash = md5(
                $this->user->id . '|' .
                $this->title . '|' .
                $this->message . '|' .
                $reference
            );

            $cacheKey = "notif_job_{$hash}";

            // Atomic deduplication across concurrent workers (15 seconds)
            if (!Cache::add($cacheKey, true, 15)) {
                BillLogger::log("[$logId] Duplicate notification job prevented for user: {$this->user->id}");
                return;
            }

            $freshUser = $this->user->fresh() ?? $this->user;
            $data = is_array($this->options['data'] ?? null) ? $this->options['data'] : [];
            if ($reference !== '' && !isset($data['reference'])) {
                $data['reference'] = $reference;
            }

            $result = $fcm->sendToUser(
                $freshUser,
                $this->title,
                $this->message,
                $data,
                $this->options
            );

            BillLogger::log("[$logId] Push notification processed for user: {$this->user->id}", [
                'success' => $result['success'] ?? false,
                'skipped' => $result['skipped'] ?? false,
            ]);
        } catch (\Throwable $e) {
            BillLogger::log("[$logId] Notification job failed for user: {$this->user->id}. Error: {$e->getMessage()}");
            throw $e;
        }
    }
}
