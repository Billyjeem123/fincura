<?php

namespace App\Http\Controllers\v1\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\NinePsbResolveAccountRequest;
use App\Services\NinePaymentService;
use App\Services\NinePSBBILLService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\JsonResponse;

class NinePaymentController extends Controller
{
    protected  $nineService;
    protected  $ninepsbbill;
    public function __construct(NinePaymentService $nineService, NinePSBBILLService $ninepsbbill)
    {
        $this->nineService = $nineService;
        $this->ninepsbbill = $ninepsbbill;
    }


    public function getBanks():JsonResponse
    {
        $result = $this->nineService->getBanksList();

        return response()->json($result, $result['success'] ? 200 : 422);
    }


    public function resolveAccount(NinePsbResolveAccountRequest $request)
    {
        $validated = $request->validated();

        return response()->json(
            $this->nineService->verifyBankAccount($validated)
        );
    }

    public function fundWallet(Request $request)
    {
        $validated = $request->validate([
            'accountNo' => 'required|string|size:10',
            'totalAmount' => 'required|string',
        ]);

        $transactionId = strtoupper(Str::random(25));


//        $result = $this->nineService->fundWallet(
//            $validated['accountNo'],
//            $validated['totalAmount'],
//            $transactionId
//        );

        $result = $this->ninepsbbill->ve(

        );

        echo json_encode($result);

//        return response()->json($result, $result['success'] ? 200 : 422);
    }





}
