<?php

namespace App\Http\Controllers\v1\Crypto;

use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Http\Requests\SellCryptoRequest;
use App\Http\Resources\CryptoTransactionResource;
use App\Http\Resources\UserTransactionResource;
use App\Models\CryptoTransaction;
use App\Services\CryptoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class CryptoController extends Controller
{
    private CryptoService $service;
    public  $tracker;

    public function __construct(CryptoService $service){

        $this->service = $service;


    }
    public function allProviders($id = null): JsonResponse
    {
        try {
            if ($id !== null) {
                $provider = $this->service->fetchSingleProvider($id);

                return Utility::outputData(true, 'Provider fetched successfully', $provider, 200);
            }

            $providers = $this->service->fetchAllProviders();

            return Utility::outputData(true, 'Providers fetched successfully', $providers, 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // specifically handle not found
            return Utility::outputData(false, 'Provider not found', [], 404);

        } catch (\Throwable $e) {
            Log::error('Error fetching crypto providers: ' . $e->getMessage());

            return Utility::outputData(false, 'Unable to fetch providers', [], 500);
        }
    }

    public function sellCrypto(SellCryptoRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();

            $transaction = $this->service->processSellOrder($validatedData, auth()->id());

            return Utility::outputData(true, 'Transaction submitted successfully. Pending admin approval.', $transaction, 201);
        } catch (\Exception $e) {
            Log::error("Error during crypto sell: " . $e->getMessage());

            return Utility::outputData(false, $e->getMessage(), [], 500);
        }
    }


    public function getCryptoDashboard(): JsonResponse
    {
        try {
            $userId = auth()->id();

            // Delegate data fetching and formatting to the Service
            $data = $this->service->getCryptoDashboardData($userId);

            return Utility::outputData(true, 'Crypto dashboard data retrieved successfully', $data, 200);
        } catch (\Exception $e) {
            Log::error("Error fetching Crypto Dashboard: " . $e->getMessage());

            return Utility::outputData(false, 'Unable to load dashboard data', [Utility::getExceptionDetails($e)], 500);
        }
    }


    public function myCryptoTransactionHistory(GlobalRequest $request, $id = null): JsonResponse
    {
        try {
            $filters = $request->validated();

            // 1. Single Transaction Detail View
            if ($id) {
                $transaction = $this->service->getUserCryptoTransactionById($id);
                if (!$transaction) {
                    return Utility::outputData(false, "Crypto transaction not found", null, 404);
                }
                return Utility::outputData(true, "Transaction retrieved", new UserTransactionResource($transaction), 200);
            }

            // 2. Paginated List View
            $transactions = $this->service->getAllUserCryptoTransactions($filters);

            return Utility::outputData(true, "Crypto transactions retrieved", [
                'data' => CryptoTransactionResource::collection($transactions['data']),
                'pagination' => $transactions['pagination']
            ], 200);

        } catch (Throwable $e) {
            Log::error("Crypto History Error: " . $e->getMessage());
            return Utility::outputData(false, "Unable to fetch crypto history", [], 500);
        }
    }

}
