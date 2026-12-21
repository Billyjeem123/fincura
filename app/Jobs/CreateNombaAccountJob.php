<?php


namespace App\Jobs;

use App\Helpers\AccountManagerLogger;
use App\Models\User;
use App\Services\NombaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CreateNombaAccountJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

   # Set retries to handle temporary API failures
    public $tries = 3;
    public $backoff = 60;

    protected $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }
    /**
     * Get the middleware the job should pass through.
     */
    public function middleware()
    {
        return [new \Illuminate\Queue\Middleware\RateLimited('nomba-api')];
    }

    public function handle(NombaService $nombaService): void
    {
       # Log the Start of the Process
        AccountManagerLogger::log("Starting Nomba account creation for User ID: {$this->user->id}", [
            'email' => $this->user->email,
            'step' => 'initialization'
        ]);

        $userData = [
            'email' => $this->user->email,
            'first_name' => $this->user->first_name,
            'last_name' => $this->user->last_name,
            'phone' => $this->user->phone,
            'id' => $this->user->id,
        ];

        try {
           # 1. Create/Test Nomba Customer
            $customerResult = $nombaService->testNombaCustomerCreation($userData);

            if (!$customerResult['success']) {
                AccountManagerLogger::log("Nomba customer creation failed for User ID: {$this->user->id}", [
                    'error' => $customerResult['message'],
                    'step' => 'customer_creation'
                ]);
                throw new \Exception('Failed to create Nomba customer: ' . $customerResult['message']);
            }

            AccountManagerLogger::log("Nomba customer verified for User ID: {$this->user->id}", [
                'nomba_ref' => $customerResult['data']['account_ref'] ?? 'N/A'
            ]);

           # 2. Create Virtual Account
            $result = $nombaService->createVirtualAccount($customerResult['data'], $this->user);

            if (!$result['success']) {
                AccountManagerLogger::log("Virtual account generation failed for User ID: {$this->user->id}", [
                    'error' => $result['message'] ?? 'Unknown error',
                    'step' => 'virtual_account_creation'
                ]);
                throw new \Exception('Failed to create Nomba account number for User ID: ' . $this->user->id);
            }

           # Final Success Log
            AccountManagerLogger::log("Successfully created Nomba virtual account for User ID: {$this->user->id}", [
                'status' => 'completed'
            ]);

        } catch (\Exception $e) {
           # Log the exception before letting the queue handle the retry
            AccountManagerLogger::log("Exception in Nomba Job for User ID: {$this->user->id}", [
                'message' => $e->getMessage(),
                'attempt' => $this->attempts()# Shows which retry attempt this is
            ]);

            throw $e;
        }
    }

    public function failed(\Throwable $exception)
    {
        AccountManagerLogger::error("Nomba Queue Final Failure", [
            'user_id' => $this->user->id,
            'error' => $exception->getMessage()
        ]);
    }
}
