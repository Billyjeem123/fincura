<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\SafeHavenWalletReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ReconcileUserSafeHavenWalletJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 120;
    public int $uniqueFor = 120;

    public function __construct(
        public readonly int $userId,
        public readonly int $lookbackDays = 7
    ) {
    }

    public function uniqueId(): string
    {
        return 'safehaven-wallet-reconcile-' . $this->userId;
    }

    public function handle(SafeHavenWalletReconciliationService $reconciler): void
    {
        $reconciler->reconcileUser($this->userId, $this->lookbackDays);
    }
}
