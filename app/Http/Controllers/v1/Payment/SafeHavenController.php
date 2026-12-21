<?php

namespace App\Http\Controllers\v1\Payment;

use App\Helpers\KycLogger;
use App\Helpers\PaymentLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\SafeHavenKycRequest;
use App\Http\Requests\SafeHavenOTPRequest;
use App\Http\Requests\SafeHavenSubAccountRequest;
use App\Services\NombaService;
use App\Services\SafeHavenApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SafeHavenController extends Controller
{
    protected $service;

    public function __construct(SafeHavenApiService $service)
    {
        $this->service = $service;
    }

    /**
     * Test authentication endpoint
     *
     * @return JsonResponse
     */
    public function testAuthentication()
    {
        $result = $this->service->getAllBanks();

//        return response()->json($result, $result['success'] ? 200 : 401);
    }


    public function getBanks()
    {
            return response()->json($this->service->getAllBanks());
    }

    public function updateSubAccount(Request $request, $id)
    {
        return response()->json(
            $this->service->getAccountDetails($id)
        );
    }


    public function resolveAccount(Request $request)
    {
        $data = $request->all();
        return response()->json(
            $this->service->resolveAccountNumber($data)
        );
    }


    public function deleteAccount(Request $request)
    {
        return response()->json(
            $this->service->deleteVirtualAccount($request->account_id)
        );
    }
    public function processAccountCreation(SafeHavenKycRequest $request): array
    {
        try {
            $validated = $request->validated();
            $user = Auth::user();

            $response = $this->service->initiateAccountCreation($validated, $user);
            if (isset($response['error'])) {
                return [
                    'success' => false,
                    'message' => $response['error'],
                    'data' => null
                ];
            }
            PaymentLogger::log('OTP send for account creation for ', ['user' => $user->id]);
            return [
                'success' => true,
                'message' => 'OTP sent successfully.',
                'data' => $response
            ];

        } catch (\Exception $e) {
            PaymentLogger::log('Safe Haven wallet account creation failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'Failed to create wallet account.',
                'error' => $e->getMessage()
            ];
        }
    }



    public function completeAccountCreation(SafeHavenOTPRequest $request): array
    {
        try {
            $validated = $request->validated();
            $user = Auth::user();

            $response = $this->service->completeAccountCreation($validated, $user);

            if (isset($response['error'])) {
                return [
                    'success' => false,
                    'message' => $response['error'],
                    'data' => null,
                ];
            }

            PaymentLogger::log('SafeHaven account creation completed successfully', [
                'user_id' => $user->id,
            ]);

            return [
                'success' => true,
                'message' => 'Wallet account created successfully.',
                'data' => $response,
            ];

        } catch (\Exception $e) {
            PaymentLogger::error('SafeHaven account creation completion failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Failed to complete wallet account creation.',
                'error' => $e->getMessage(),
            ];
        }
    }



    public function createIndividualSubAccount(SafeHavenSubAccountRequest $request): array
    {
        try {
            $validated = $request->validated();
            $user = Auth::user();

            $response = $this->service->createSubAccount($validated, $user);

            if (!$response || isset($response['error'])) {
                return [
                    'success' => false,
                    'message' => $response['error'] ?? 'Sub-account creation failed',
                    'data' => null,
                ];
            }

            KycLogger::log('SafeHaven sub-account created successfully', [
                'user_id' => $user->id,
            ]);

            return [
                'success' => true,
                'message' => 'Sub-account created successfully',
                'data' => $response,
            ];

        } catch (\Throwable $e) {
            PaymentLogger::error('SafeHaven sub-account creation failed', [
                'user_id' => $user->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Failed to create sub-account',
            ];
        }
    }




}
