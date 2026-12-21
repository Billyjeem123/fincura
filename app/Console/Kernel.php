<?php

namespace App\Console;

use App\Jobs\ProcessPendingBillTransaction;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Route periodic bill polling to its own queue with a 10-minute overlap lock
        // so it can never starve critical transfer jobs on 'default' or stack thousands of duplicates.
        $schedule->job(new ProcessPendingBillTransaction(), 'bills')
            ->everyMinute()
            ->withoutOverlapping(10);

        $schedule->command('devices:lift-restrictions')
            ->hourly()
            ->withoutOverlapping();

        $schedule->command('logs:archive')
            ->daily()
            ->withoutOverlapping();

        // Runs at 12:00 AM, 5:00 AM, 10:00 AM, 3:00 PM, and 8:00 PM daily.
        $schedule->command('strowallet:sync-pending-kyc')
            ->cron('0 0,5,10,15,20 * * *')
            ->withoutOverlapping(4);

        $schedule->command('sweeps:reconcile-revenue --hours=48 --batch=100')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();

        $schedule->command('revenue:retry-failed-usd-sweeps --limit=50')
            ->everyThirtyMinutes()
            ->withoutOverlapping(15)
            ->onOneServer();

        $schedule->command('safehaven:reconcile-wallets --hours=48 --days=7')
            ->dailyAt('02:00')
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('migrations:retry-failed --limit=25')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
