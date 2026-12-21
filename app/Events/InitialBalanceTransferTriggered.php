<?php

namespace App\Events;

use App\Models\User;
use App\Models\VirtualAccount;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class InitialBalanceTransferTriggered
{
    use Dispatchable, SerializesModels;

    public $account;
    public $user;

    /**
     * @param VirtualAccount $account The newly created account model
     */
    public function __construct($user, $account)
    {
        $this->account = $account;
        $this->user = $user;
    }
}
