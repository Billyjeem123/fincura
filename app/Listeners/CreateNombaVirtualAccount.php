<?php

namespace App\Listeners;

use App\Events\UserVerifiedForNomba;
use App\Helpers\KycLogger;
use App\Services\NombaService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

class CreateNombaVirtualAccount
{
    /**
     * Create the event listener.
     */
    protected $nombaService;

    public function __construct(NombaService $nombaService)
    {
        $this->nombaService = $nombaService;
    }

    /**
     * Handle the event.
     */
    public function handle(UserVerifiedForNomba $event): void
    {
        try {
            $formattedData = $this->nombaService->testNombaCustomerCreation($event->validatedData);
            $this->nombaService->createVirtualAccount($formattedData['data'], $event->user);

            KycLogger::log("Nomba virtual account created successfully for User: {$event->user->id}");

        } catch (\Exception $e) {
            KycLogger::error("Event Listener Error: Failed to create Nomba account", [
                'user_id' => $event->user->id,
                'error' => $e->getMessage()
            ]);

            throw $e;
        }
    }
}
