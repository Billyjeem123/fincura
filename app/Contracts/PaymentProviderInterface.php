<?php

namespace App\Contracts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

interface PaymentProviderInterface
{
    public function getBanks(): JsonResponse;

    public function resolveAccount(Request $request): JsonResponse;

    public function transferToBank(Request $request): JsonResponse;
}
