<?php

namespace App\Http\Controllers\v1\Payment;

use App\Http\Controllers\Controller;
use App\Services\PaymentVendingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class UnifiedTransferController extends Controller
{
    public function __construct(private readonly PaymentVendingService $paymentVendingService)
    {
    }

    public function getBanks(): JsonResponse
    {
        try {
            return $this->paymentVendingService->getBanks();
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Payment service is currently misconfigured. Please contact support.',
                'data'    => [],
            ], 503);
        }
    }

    public function resolveAccount(Request $request): JsonResponse
    {
        try {
            return $this->paymentVendingService->resolveAccount($request);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Payment service is currently misconfigured. Please contact support.',
                'data'    => [],
            ], 503);
        }
    }

    public function transferToBank(Request $request): JsonResponse
    {
        try {
            return $this->paymentVendingService->transferToBank($request);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Payment service is currently misconfigured. Please contact support.',
                'data'    => [],
            ], 503);
        }
    }
}
