<?php

namespace App\Services;

use App\Helpers\Utility;
use App\Http\Controllers\v1\Betting\BettingController;
use App\Http\Controllers\v1\Betting\NCWalletController;
use App\Models\PaymentServiceCharges;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;


class BettingVendingService
{

    /**
     * Map of provider key => betting controller/service class.
     * Classes are NOT instantiated on boot — resolved lazily on demand.
     */
    private const BETTING_SERVICES = [
        'ncwallet'  => NCWalletController::class,
        'redbiller' => BettingController::class,
        '9psb'      => NinePSBBILLService::class,
    ];

    public function __construct()
    {
       #  Zero eager instantiation.
       #  Providers are resolved from the Laravel container only when requested.
    }

    /**
     * Fetch the list of available betting platforms/sites.
     */
    public function getBetsitesList(): JsonResponse
    {
        return $this->processVendingList(
            'sitelist',
            'getBetSites'
        );
    }

    /**
     * Verify a customer's betting account.
     *
     * @param mixed $data
     */
    public function verifyBettingAccount($data)
    {
        return $this->processVendingList(
            'account_verification',
            'verifyBettingAccount',
            $data
        );
    }

    /**
     * Fund a customer's betting account.
     *
     * @param mixed $request
     */
    public function fundBettingAccount($request): JsonResponse
    {
        return $this->processVendingList(
            'betting_funding',
            'fundBettingAccount',
            $request
        );
    }

    /**
     * Dynamically execute a method on the active betting provider service.
     */
    private function processVendingList(string $type, string $method, $param = null): JsonResponse
    {
        $activeProvider = $this->preferredBillProvider();
        $service = $this->resolveVendingService($activeProvider);

        if (!$service || !method_exists($service, $method)) {
            return response()->json([
                'status'  => false,
                'message' => "Invalid {$type} betting provider or method [{$method}] on [{$activeProvider}]"
            ], 400);
        }

        $reflection = new \ReflectionMethod($service, $method);
        if ($reflection->getNumberOfParameters() > 0 && $param !== null) {
            return $service->$method($param);
        }

        return $service->$method();
    }

    /**
     * Determine the active preferred provider from database/settings.
     */
    public function preferredBillProvider(): string
    {
        $provider = Settings::get('preferred_betting_provider', Settings::get('preferred_provider'));

        $supportedProviders = array_keys(self::BETTING_SERVICES);

        return in_array($provider, $supportedProviders, true)
            ? $provider
            : 'ncwallet'; #  Default fallback provider
    }

    /**
     * Lazily instantiate only the required vending service using Laravel Container.
     */
    private function resolveVendingService(string $providerKey): ?object
    {
        $class = self::BETTING_SERVICES[$providerKey] ?? null;

        return $class ? app($class) : null;
    }
}
