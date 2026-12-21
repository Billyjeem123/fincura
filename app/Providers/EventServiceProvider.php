<?php

namespace App\Providers;

use App\Events\AccountRegistered;
use App\Listeners\AccountRegisteredListener;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        AccountRegistered::class => [
            AccountRegisteredListener::class,
        ],
        \App\Events\PushNotificationEvent::class => [
            \App\Listeners\HandlePushNotification::class,
        ],
        \App\Events\UserNgnDisbursementRequested::class => [
            \App\Listeners\ProcessSafeHavenDisbursement::class,
            ],

        \App\Events\ReferralRewardEarned::class => [
            \App\Listeners\HandleReferralReward::class,
        ],

        \App\Events\InitialBalanceTransferTriggered::class => [
            \App\Listeners\ProcessInitialTransfer::class,
        ],
        \App\Events\UserVerifiedForNomba::class => [
            \App\Listeners\CreateNombaVirtualAccount::class,
        ],
        \App\Events\UsdtSoldEvent::class => [
            \App\Listeners\ProcessUsdtSalePayout::class,
        ],
    ];

    /**
     * Register any events for your application.
     */
    public function boot(): void
    {
        //
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
