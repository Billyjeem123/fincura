<?php
namespace App\Events;

use App\Models\User;
use App\Models\TransactionLog;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UsdtSoldEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public User $user,
        public TransactionLog $transactionLog,
        public float $payoutAmount,
        public string $reference
    ) {}
}
