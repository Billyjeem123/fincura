<?php
declare(strict_types=1);

namespace App\Events;

use App\Models\TransactionLog;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserNgnDisbursementRequested
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly TransactionLog $transaction,
        public readonly string $amount,
        public readonly string $serviceType = 'conversion',
        public readonly ?string $narration = null,
    ) {}
}
