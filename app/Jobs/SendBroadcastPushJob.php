<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\FCMService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendBroadcastPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 30, 60];

    public function __construct(
        public string $title,
        public string $message,
        public string $recipientType = 'all',
        public array $specificUserIds = [],
        public array $options = []
    ) {
        $this->afterCommit();
    }

    public function handle(FCMService $fcm): void
    {
        $query = User::query()
            ->select(['id', 'device_token'])
            ->whereNotNull('device_token')
            ->where('device_token', '!=', '');

        if ($this->recipientType === 'specific') {
            $ids = array_values(array_filter(array_map('intval', $this->specificUserIds)));
            if (empty($ids)) {
                return;
            }
            $query->whereIn('id', $ids);
        }

        $totalSuccess = 0;
        $totalFailure = 0;
        $totalCleared = 0;

        $query->chunkById(500, function ($users) use ($fcm, &$totalSuccess, &$totalFailure, &$totalCleared): void {
            $tokens = $users->pluck('device_token')->filter()->values()->all();
            if (empty($tokens)) {
                return;
            }

            $result = $fcm->sendToMultipleDevices(
                $tokens,
                $this->title,
                $this->message,
                ['category' => $this->options['category'] ?? 'general'],
                $this->options
            );

            $totalSuccess += (int) ($result['success_count'] ?? 0);
            $totalFailure += (int) ($result['failure_count'] ?? 0);

            $invalidTokens = $result['invalid_tokens'] ?? [];
            if (!empty($invalidTokens)) {
                $totalCleared += User::whereIn('device_token', $invalidTokens)
                    ->update(['device_token' => null]);
            }
        });

        Log::info('[FCM-BROADCAST] Broadcast push completed.', [
            'title'          => $this->title,
            'recipient_type' => $this->recipientType,
            'success_count'  => $totalSuccess,
            'failure_count'  => $totalFailure,
            'tokens_cleared' => $totalCleared,
        ]);
    }
}
