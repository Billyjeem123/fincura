<?php

namespace App\Console\Commands;

use App\Models\UserDevice;
use Illuminate\Console\Command;

class LiftNewDeviceRestrictions extends Command
{
    protected $signature = 'devices:lift-restrictions';
    protected $description = 'Lift new device restrictions after 24 hours';

    public function handle()
    {
        $updated = UserDevice::where('is_new_device', true)
            ->where('restriction_lifted_at', '<=', now())
            ->update([
                'is_new_device' => false,
                'restriction_lifted_at' => now()
            ]);

        $this->info("Lifted restrictions for {$updated} devices.");

        return Command::SUCCESS;
    }
}
