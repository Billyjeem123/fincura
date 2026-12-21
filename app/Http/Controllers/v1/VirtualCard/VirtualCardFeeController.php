<?php

namespace App\Http\Controllers\v1\VirtualCard;

use App\Helpers\Utility;
use App\Helpers\VirtualLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\CalculateVirtualCardFee;
use App\Http\Requests\GlobalRequest;
use App\Models\Settings;
use App\Services\StrollWalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class VirtualCardFeeController extends Controller
{
    public  $service;

    public function __construct(StrollWalletService $service)
    {
        $this->service = $service;
    }
    /**
     * Get all virtual card fee settings
     *
     * GET /api/virtual-card/fees
     */
    public function index()
    {
        try {
            $settings = [
                'virtual_card_topup_fee' => Utility::getFeeStructure('virtual_card_topup_fee'),
                'virtual_card_creation_fee' => Utility::getFeeStructure('virtual_card_creation_fee'),
                'virtual_card_account_fee' => Utility::getFeeStructure('virtual_card_account_fee'),
                'dollar_conversion_rate' => Utility::getAppBuyRate(),
                'withdrawal_fee' => Utility::getFeeStructure('withdrawal_fee'),
                'virtual_card_withdrawal_dollar_conversion_rate' =>   Utility::getAppSellRate(),

//
//                'virtual_card_topup_fee' => Utility::getFeeStructure('virtual_card_topup_fee'),
//                'virtual_card_creation_fee' => Utility::getFeeStructure('virtual_card_creation_fee'),
//                'virtual_card_account_fee' => Utility::getFeeStructure('virtual_card_account_fee'),
//                'dollar_conversion_rate' => floatval(Settings::get('dollar_conversion_rate', 0)),
//                'withdrawal_fee' => (Utility::getFeeStructure('withdrawal_fee', 0)),
//                'virtual_card_withdrawal_dollar_conversion_rate' => floatval(Settings::get('virtual_card_withdrawal_dollar_conversion_rate', 0)),
            ];

            return response()->json([
                'status' => 'success',
                'message' => 'Fee settings retrieved successfully',
                'data' => $settings
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve fee settings',
                'error' => $e->getMessage()
            ], 500);
        }
    }




    /**
     * Get specific fee setting
     *
     * GET /api/virtual-card/fees/{type}
     *
     * @param string $type (virtual_card_topup_fee, virtual_card_creation_fee, virtual_card_account_fee, dollar_conversion_rate)
     */
    public function show($type)
    {
        try {
            $allowedTypes = [
                'virtual_card_topup_fee',
                'virtual_card_creation_fee',
                'virtual_card_account_fee',
                'dollar_conversion_rate'
            ];

            if (!in_array($type, $allowedTypes)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid setting type',
                    'allowed_types' => $allowedTypes
                ], 400);
            }

            if ($type === 'dollar_conversion_rate') {
                $data = floatval(Settings::get($type, 0));
            } else {
                $data = Utility::getFeeStructure($type);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Fee setting retrieved successfully',
                'data' => $data
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve fee setting',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function calculate(CalculateVirtualCardFee $request)
    {
        try {

            $validated = $request->validated();

            $amount = $validated['amount'];
            $feeType = $validated['fee_type'];

            $calculation = Utility::calculateFee($amount, $feeType);

            return response()->json([
                'status' => 'success',
                'message' => 'Fee calculated successfully',
                'data' => [
                    'amount' => floatval($amount),
                    'fee' => $calculation['fee'],
                    'total' => $calculation['total'],
                    'breakdown' => $calculation['breakdown'],
                    'fee_structure' => Utility::getFeeStructure($feeType)
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to calculate fee',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Calculate fees for multiple amounts at once
     *
     * POST /api/virtual-card/fees/calculate-bulk
     *
     * Body: {
     *   "amounts": [10, 50, 100, 500],
     *   "fee_type": "virtual_card_creation_fee"
     * }
     */
    public function calculateBulk(Request $request)
    {
        try {

            $amounts = $request->amounts;
            $feeType = $request->fee_type;

            $calculations = [];
            foreach ($amounts as $amount) {
                $calculation = Utility::calculateFee($amount, $feeType);
                $calculations[] = [
                    'amount' => floatval($amount),
                    'fee' => $calculation['fee'],
                    'total' => $calculation['total']
                ];
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Fees calculated successfully',
                'data' => [
                    'calculations' => $calculations,
                    'fee_structure' => Utility::getFeeStructure($feeType)
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to calculate fees',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get formatted fee display for frontend
     *
     * GET /api/virtual-card/fees/display/{type}
     */
    public function display($type)
    {
        try {
            $allowedTypes = [
                'virtual_card_topup_fee',
                'virtual_card_creation_fee',
                'virtual_card_account_fee'
            ];

            if (!in_array($type, $allowedTypes)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid setting type'
                ], 400);
            }

            $display = Utility::formatFeeDisplay($type);
            $structure = Utility::getFeeStructure($type);

            return response()->json([
                'status' => 'success',
                'message' => 'Fee display retrieved successfully',
                'data' => [
                    'display' => $display,
                    'structure' => $structure
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve fee display',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update fee setting (Admin only)
     *
     * POST /api/virtual-card/fees/update
     *
     * Body: {
     *   "setting_type": "virtual_card_creation_fee",
     *   "fee_type": "fixed_plus_percentage",
     *   "fixed_fee": 3.00,
     *   "percentage_fee": 2.5
     * }
     *
     * OR for conversion rate:
     * Body: {
     *   "setting_type": "dollar_conversion_rate",
     *   "conversion_rate": 1650.00
     * }
     */
    public function update(Request $request)
    {
        try {
            // Validate setting type first
            $validator = Validator::make($request->all(), [
                'setting_type' => 'required|string|in:virtual_card_topup_fee,virtual_card_creation_fee,virtual_card_account_fee,dollar_conversion_rate',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Handle dollar conversion rate separately
            if ($request->setting_type === 'dollar_conversion_rate') {
                $validator = Validator::make($request->all(), [
                    'conversion_rate' => 'required|numeric|min:0',
                ]);

                if ($validator->fails()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Validation failed',
                        'errors' => $validator->errors()
                    ], 422);
                }

                Settings::set('dollar_conversion_rate', $request->conversion_rate);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Dollar conversion rate updated successfully',
                    'data' => [
                        'conversion_rate' => floatval($request->conversion_rate)
                    ]
                ], 200);
            }

            // Validate fee structure
            $validator = Validator::make($request->all(), [
                'fee_type' => 'required|string|in:fixed,percentage,fixed_plus_percentage',
                'fixed_fee' => 'nullable|numeric|min:0',
                'percentage_fee' => 'nullable|numeric|min:0|max:100',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Prepare fee structure
            $feeStructure = [
                'fee_type' => $request->fee_type,
                'fixed_fee' => floatval($request->fixed_fee ?? 0),
                'percentage_fee' => floatval($request->percentage_fee ?? 0),
            ];

            // Validate that at least one fee is set
            if ($feeStructure['fixed_fee'] == 0 && $feeStructure['percentage_fee'] == 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Please provide at least one fee value (fixed or percentage)',
                ], 422);
            }

            // Save the setting
            Settings::set($request->setting_type, json_encode($feeStructure));

            return response()->json([
                'status' => 'success',
                'message' => 'Fee setting updated successfully',
                'data' => [
                    'setting_type' => $request->setting_type,
                    'fee_structure' => $feeStructure
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update fee setting',
                'error' => $e->getMessage()
            ], 500);
        }
    }









}
