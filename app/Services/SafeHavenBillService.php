<?php

namespace App\Services;

use App\Events\PushNotificationEvent;
use App\Helpers\BillLogger;
use App\Helpers\Utility;
use App\Models\PaymentServiceCharges;
use App\Models\TransactionLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Predis\Command\Redis\SADD;

class SafeHavenBillService
{
    private array $dataAirtimeList = [];
    private array $cableList = [];
    private array $electricityList = [];
    private array $waecServices = [];
    private array $jambServices = [];
    private array $broadBandServices = [];

    private array $betsites = [];
    private  $service;
    public function __construct()
    {

        $this->dataAirtimeList = [
            ['name' => 'Mtn', 'img' => url('assets/images/vtu/mtn.jpg'), 'airtime_code' => "61efacbcda92348f9dde5f92", 'data_code' => "mtn-data"],
            ['name' => '9mobile', 'img' => url('assets/images/vtu/etisalat.jpg'), 'airtime_code' => "61efacdeda92348f9dde5f9b", 'data_code' => "etisalat-data"],
            ['name' => 'Airtel', 'img' => url('assets/images/vtu/airtel.jpg'), 'airtime_code' => "61efacd3da92348f9dde5f98", 'data_code' => "airtel-data"],
            ['name' => 'Glo', 'img' => url('assets/images/vtu/glo.jpg'), 'airtime_code' => "61efacc8da92348f9dde5f95", 'data_code' => "glo-data"],
        ];

        $this->cableList = [
            ['name' => 'DSTV', 'img' => url('assets/images/cable/dstv.jpg'), 'serviceID' => "dstv", 'convenience_fee' => 0],
            ['name' => 'GOTv Payment', 'img' => url('assets/images/cable/gotv.jpg'), 'serviceID' => "gotv", 'convenience_fee' => 0],
            ['name' => 'StarTimes Subscription', 'img' => url('assets/images/cable/startimes.jpg'), 'serviceID' => "startimes", 'convenience_fee' => 0],
            ['name' => 'ShowMax', 'img' => url('assets/images/cable/showmax.jpg'), 'serviceID' => "showmax", 'convenience_fee' => 0]
        ];

        $this->electricityList = [
            ['name' => 'Ikeja Electric - IKEDC', 'img' => url('assets/images/electricity/ikeja.png'), 'serviceID' => "BP-IKEJA", 'convenience_fee' => 0],
            ['name' => 'Eko Electric - EKEDC', 'img' => url('assets/images/electricity/ekedc.jpg'), 'serviceID' => "BP-EKO", 'convenience_fee' => 0],
            ['name' => 'Kano Electric - KEDCO', 'img' => url('assets/images/electricity/kano.png'), 'serviceID' => "BP-KANO", 'convenience_fee' => 0],
            ['name' => 'Port Harcourt Electric - PHED', 'img' => url('assets/images/electricity/ph.jpeg'), 'serviceID' => "BP-PH", 'convenience_fee' => 0],
            ['name' => 'Jos Electric - JED', 'img' => url('assets/images/electricity/jos.jpeg'), 'serviceID' => "BP-JOS", 'convenience_fee' => 0],
            ['name' => 'Ibadan Electric - IBEDC', 'img' => url('assets/images/electricity/ibd.png'), 'serviceID' => "BP-IBADAN", 'convenience_fee' => 0],
            ['name' => 'Kaduna Electric - KAEDCO', 'img' => url('assets/images/electricity/kaduna.jpeg'), 'serviceID' => "BP-KADUNA", 'convenience_fee' => 0],
            ['name' => 'Abuja Electric - AEDC', 'img' => url('assets/images/electricity/abuja.jpeg'), 'serviceID' => "BP-ABUJA", 'convenience_fee' => 0],
            ['name' => 'Enugu Electric - EEDC', 'img' => url('assets/images/electricity/enugu.png'), 'serviceID' => "BP-ENUGU", 'convenience_fee' => 0],
            ['name' => 'Benin Electric - BEDC', 'img' => url('assets/images/electricity/benin.jpeg'), 'serviceID' => "BP-BENIN", 'convenience_fee' => 0],
        ];

        $this->waecServices = [
            ['name' => 'WAEC Result Checker', 'serviceID' => "waec", 'convenience_fee' => 0],
            ['name' => 'WAEC Registration', 'serviceID' => "waec-registration", 'convenience_fee' => 0],
        ];
        $this->broadBandServices = [
            ['name' => 'Simile Data', 'serviceID' => "smile-direct  ", 'convenience_fee' => 0],
            ['name' => 'Spectranet', 'serviceID' => "spectranet", 'convenience_fee' => 0],
        ];
        $this->jambServices = [
            ['name' => 'Jamb Pin', 'serviceID' => "jamb", 'convenience_fee' => 0],
        ];


        $this->betsites =[
            '1XBET'        => 'https://api.live.redbiller.com/logos/betting/1.5/1xbet.png',
            'ACCESSBET'    => 'https://api.live.redbiller.com/logos/betting/1.5/accessbet.png',
            'BANGBET'      => 'https://api.live.redbiller.com/logos/betting/1.5/bangbet.png',
            'BET9JA'       => 'https://api.live.redbiller.com/logos/betting/1.5/bet9ja.png',
            'BETBABA'      => 'https://api.live.redbiller.com/logos/betting/1.5/betbaba.png',
            'BETGR8'       => 'https://api.live.redbiller.com/logos/betting/1.5/betgr8.png',
            'BETKING'      => 'https://api.live.redbiller.com/logos/betting/1.5/betking.png',
            'BETLAND'      => 'https://api.live.redbiller.com/logos/betting/1.5/betland.png',
            'BETWAY'       => 'https://api.live.redbiller.com/logos/betting/1.5/betway.png',
            'CLOUDBET'     => 'https://api.live.redbiller.com/logos/betting/1.5/cloudbet.png',
            'ELIESTLOTTO'  => 'https://api.live.redbiller.com/logos/betting/1.5/eliest-lotto.png',
            'FOOTBALLDOTCOM'=> 'https://api.live.redbiller.com/logos/betting/1.5/footballdotcom.png',
            'FRAPAPA'      => 'https://api.live.redbiller.com/logos/betting/1.5/frapapa.png',
            'GREENLOTTO'   => 'https://api.live.redbiller.com/logos/betting/1.5/green-lotto.png',
            'HALLABET'     => 'https://api.live.redbiller.com/logos/betting/1.5/hallabet.png',
            'LIVESCOREBET' => 'https://api.live.redbiller.com/logos/betting/1.5/livescorebet.png',
            'MERRYBET'     => 'https://api.live.redbiller.com/logos/betting/1.5/merrybet.png',
            'MLOTTO'       => 'https://api.live.redbiller.com/logos/betting/1.5/mlotto.png',
            'MSPORT'       => 'https://api.live.redbiller.com/logos/betting/1.5/msport.png',
            'NAIJABET'     => 'https://api.live.redbiller.com/logos/betting/1.5/naijabet.png',
            'NAIRABET'     => 'https://api.live.redbiller.com/logos/betting/1.5/nairabet.png',
            'SPORTYBET'    => 'https://api.live.redbiller.com/logos/betting/1.5/sportybet.png',
            'SUPABET'      => 'https://api.live.redbiller.com/logos/betting/1.5/supabet.png',
            'SUREBET'      => 'https://api.live.redbiller.com/logos/betting/1.5/surebet.png',
            'WESTERN_LOTTO'=> 'https://api.live.redbiller.com/logos/betting/1.5/western-lotto.png',
        ];

    }





    public function getAirtimeList(): \Illuminate\Http\JsonResponse
    {
        $airtimeList = array_map(function ($service) {
            unset($service['data_code']);
            return $service;
        }, $this->dataAirtimeList);
        return response()->json([
            'status' => true,
            'message' => "Airtime list retrieved successfully",
            'airtime_list' => array_values($airtimeList) // Renaming the key
        ], 200);
    }

    public function authenticate($method, $endpoint, $data)
    {
        $auth = new SafeHavenApiService();
        Log::info("data passed", ['data' => $data]);
        $response = $auth->makeAuthenticatedRequestInJson($method, $endpoint, $data);

        if ($response && $response->successful()) {
            return $response->json();
        }
        $errorBody = $response ? $response->body() : 'No response from server';
        throw new \Exception("SafeHaven API request failed: " . $errorBody);
    }


    public function getElectricityList(): JsonResponse
    {
        $electricityList = $this->electricityList;
        return response()->json([
            'status' => true,
            'message' => "Electricity list retrieved successfully",
            'electricity_list' => $electricityList
        ], 200);
    }


    public function buyElectricity($data)
    {
        $account_number  = Auth()->user()->virtual_accounts[0]->account_number;
        try {
            $reference =  self::generateRequestId();
            $data_to_send = [
                'customerId' => $data['meter_number'],
                'billerId' => $data['electricity_type'],
                'customerPhone' => $data['phone_number'],
                'amount' => $data['amount'],
                'customerName' => trim(Auth::user()->first_name . ' ' . Auth::user()->last_name),
                'otherField' => "",
                'itemId' => $this->checkElectricityType($data['variation_code']),
                "debitAccount" => $account_number,
                'transactionReference' => $reference,
            ];
            BillLogger::log("Responses passed", ['data' => $data_to_send]);
            $response =  $this->authenticate('POST', '/vas/pay/airtime', $data_to_send);
            return self::process_response($response, $data);
        } catch (\Throwable $e) {
            self::handleFailedTransaction($data['transaction_id'], $data);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ]);

        }
    }



    public function buyCable($data)
    {
        $account_number  = Auth()->user()->virtual_accounts[0]->account_number;
        $reference = self::generateRequestId();
        try {
            $data_to_send = [
                'customerId' => $data['smartcard'],
                'billerId' => $this->get9PSBCableType(['cable_type ']),
                'customerPhone' => $data['phone_number'],
                'amount' => $data['amount'],
                'customerName' => trim(Auth::user()->first_name . ' ' . Auth::user()->last_name),
                'otherField' => "",
                // 'variation_code' => $data['variation_code'],
                "debitAccount" => $account_number,
                'transactionReference' => $reference,
            ];

            $response =  $this->authenticate('POST', '/vas/pay/airtime', $data_to_send);
            return self::process_response($response, $data);
        } catch (\Throwable $e) {

            self::handleFailedTransaction($data['transaction_id'], $data);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ]);

        }
    }

    public function getDataList(): JsonResponse
    {
        $airtimeList = array_map(function ($service) {
            unset($service['airtime_code']);
            return $service;
        }, $this->dataAirtimeList);
        return response()->json([
            'status' => true,
            'message' => "Data list retrieved successfully",
            'airtime_list' => array_values($airtimeList)
        ], 200);
    }


    public function get9PSBCableType($type): string
    {
        if ($type === "dstv") {
            return "CW-DSTV";
        } elseif ($type === "gotv") {
            return "CW-GOTV";
        } else {
            return "CW-STARTIMES";
        }
    }

    public function getElectricitySubOption($type): JsonResponse
    {
        $host = $this->base_url . "/vas/api/v1/billspayment/fields/$type";
        $response = self::sendApiRequest($host, [], 'GET');

        // If $response is already an array, no need to json_decode
        if (isset($response['data'])) {
            $variations = [];

            // Find the itemId field (the one with PREPAID/POSTPAID options)
            foreach ($response['data'] as $field) {
                if (isset($field['fieldName']) && $field['fieldName'] == 'itemId' && isset($field['items'])) {
                    foreach ($field['items'] as $item) {
                        $variations[] = [
                            'variation_code' => strtolower($item['itemName']), // prepaid, postpaid
                            'name' => ucfirst(strtolower($item['itemName'])), // Prepaid, Postpaid
                            'variation_amount' => '0.00',
                            'fixedPrice' => 'Yes'
                        ];
                    }
                }
            }

            return response()->json([
                'status' => true,
                'message' => "Electricity list retrieved successfully",
                'data' => $variations
            ]);
        } else {
            return response()->json([
                'status' => false,
                'message' => "Unable to retrieve data",
            ]);
        }
    }

    public function getCableSubOption($type): JsonResponse
    {
        $psbType  = $this->get9PSBCableType($type);
        $host = $this->base_url . "/vas/api/v1/billspayment/fields/$psbType";
        $response = self::sendApiRequest($host, [], 'GET');
        if (!is_array($response)) {
            $response = json_decode($response, true);
        }
        if (!isset($response['status']) || $response['status'] !== 'success' || !isset($response['data'])) {
            return response()->json([
                'status' => false,
                'message' => "Unable to retrieve data"
            ]);
        }

        $variations = [];

        // Loop through fields
        foreach ($response['data'] as $field) {

            // Target the "itemId" field (bouquets)
            if (
                isset($field['fieldName']) &&
                $field['fieldName'] === 'itemId' &&
                isset($field['items']) &&
                is_array($field['items'])
            ) {
                foreach ($field['items'] as $item) {

                    // Extract amount
                    $amount = isset($item['amount']) ? number_format((float)$item['amount'], 2, '.', '') : "0.00";

                    // Build variations object
                    $variations[] = [
                        "variation_code"   => strtolower($item['itemId']),
                        "name"             => $item['itemName'],
                        "variation_amount" => $amount,
                        "fixedPrice"       => "Yes"
                    ];
                }
            }
        }

        return response()->json([
            'status' => true,
            'message' => "Data list retrieved successfully",
            'data' => $variations
        ]);
    }


    public function checkElectricityType(string $variation): string
    {
        if ($variation === 'prepaid') {
            return 'VT01';
        }

        return 'VT02';
    }


    public function getDataSubOption(): JsonResponse
    {
        $sub_code = request('data_code');
        $host = rtrim($this->base_url, '/') . "/vas/api/v1/topup/dataPlans?phone=" . $sub_code;

        $response_array = self::sendApiRequest($host, [], 'GET');

        // Ensure it's an array
        if (!is_array($response_array)) {
            $response_array = json_decode($response_array, true) ?? [];
        }

        if (!empty($response_array['success']) || (!empty($response_array['status']) && $response_array['status'] == 'success')) {

            $formattedData = [];
            $dataList = $response_array['data'] ?? [];

            foreach ($dataList as $item) {
                // Map all items into variation-style structure
                $formattedData[] = [
                    'variation_code'   => $item['productId'] ?? 'N/A',
                    'name'             => ($item['productId'] ?? '')
                        . ' - ' . ($item['dataBundle'] ?? '')
                        . ' - ' . ($item['validity'] ?? ''),
                    'variation_amount' => $item['amount'] ?? '0.00',
                    'fixedPrice'       => 'Yes'
                ];
            }

            return response()->json([
                'status'  => true,
                'message' => "Data list retrieved successfully",
                'data'    => $formattedData
            ]);

        } else {
            return response()->json([
                'status'  => false,
                'message' => $response_array['message'] ?? "Unable to retrieve data",
                'data'    => []
            ]);
        }
    }


    public function verifyElectricity($data): JsonResponse
    {
        $host = $this->base_url . "/vas/api/v1/billspayment/validate";
        $data_to_send = [
            'customerId' => $data['meter_number'],
            'amount' => $data['amount'] ?? "1000",
            'billerId' => $data['type'],
            "itemId" => $this->checkElectricityType($data['payment_type']),
        ];

        $response = self::sendApiRequest($host, $data_to_send, 'POST');
        $response_array = is_array($response) ? $response : json_decode($response, true);

        if (!is_array($response_array)) {
            return response()->json([
                'status' => false,
                'message' => "Invalid API response",
            ], 500);
        }

        // Check the response status
        $api_status = strtolower($response_array['status'] ?? '');
        $api_message = $response_array['message'] ?? 'Unable to verify meter';
        $api_data = $response_array['data'] ?? [];

        if ($api_status === 'success') {
            return response()->json([
                'status' => true,
                'message' => $api_message,
                'data' => $api_data
            ]);
        }

        // For failure cases
        return response()->json([
            'status' => false,
            'message' => $api_message,
            'data' => $api_data
        ]);
    }


    public function verifyCable($data):JsonResponse
    {
        $host = $this->vt_base_url."merchant-verify";
        $data_to_send  = [
            'billersCode' =>  $data['smart_card'],
            'serviceID' => $data['type']

        ];
        $response = VtPassService::sendApiRequest($host, $data_to_send,'POST');
        $response_array = json_decode($response, true);
        if ($response_array['code'] == '000') {
            return response()->json([
                'status' => true,
                'message' => "Verification successfully",
                'data' => $response_array['content']
            ]);
        }else{
            return response()->json([
                'status' => false,
                'message' => "Unable to verify data",
            ]);
        }

    }
    public function verifyCable001($data): JsonResponse
    {
        $host = $this->base_url . "/vas/api/v1/billspayment/validate";
        $data_to_send = [
            'customerId' => $data['smart_card'],
            'amount' => $data['amount'] ?? "1000",
            'billerId' => $this->get9PSBCableType($data['type']),
            "itemId" => $data['variation_code'],
        ];

        $response = self::sendApiRequest($host, $data_to_send, 'POST');
        $response_array = is_array($response) ? $response : json_decode($response, true);

        if (!is_array($response_array)) {
            return response()->json([
                'status' => false,
                'message' => "Invalid API response",
            ], 500);
        }

        // Check the response status
        $api_status = strtolower($response_array['status'] ?? '');
        $api_message = $response_array['message'] ?? 'Unable to verify meter';
        $api_data = $response_array['data'] ?? [];

        if ($api_status === 'success') {
            return response()->json([
                'status' => true,
                'message' => $api_message,
                'data' => $api_data
            ]);
        }

        // For failure cases
        return response()->json([
            'status' => false,
            'message' => $api_message,
            'data' => $api_data
        ]);
    }


    public function buyData($data):JsonResponse
    {

        $account_number  = Auth()->user()->virtual_accounts[0]->account_number;
        try{
            $reference = self::generateRequestId();
            $data_to_send = [
                'phoneNumber'  => $data['phone_number'],
                'amount'  => $data['amount'],
                'debitAccount'  => $account_number,
                'network' => $this->getProductName($data['product_code']),
                'productId' => $data['variation_code'],
                'transactionReference'  => $reference,
            ];
            $response =  $this->authenticate('POST', '/vas/pay/airtime', $data_to_send);
            return self::process_response($response, $data);
        }catch (\Throwable $e){

            self::handleFailedTransaction($data['transaction_id'], $data);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ]);

        }
    }

    public function getCableList(): JsonResponse
    {
        $cableList = $this->cableList;
        return response()->json([
            'status' => true,
            'message' => "Cable list retrieved successfully",
            'cable_list' =>$cableList
        ], 200);
    }


    public function buyAirtime($data)
    {
        $account_number  = Auth()->user()->virtual_accounts[0]->account_number;
        $reference  =  self::generateRequestId();
        try{
            $data_to_send = [
                'phoneNumber'       => (string) $data['phone_number'],
                'serviceCategoryId' => (string) $data['product_code'],
                'amount'            => (float) $data['amount'],
                'debitAccountNumber'=> $account_number,
                'channel'           => "WEB",
                'statusUrl'         => "https://webhook.site/8b405909-6247-4403-a41f-09d47e4765af",
                'externalReference' => (string) $reference,
            ];
            $response =  $this->authenticate('POST', '/vas/pay/airtime', $data_to_send);
            return self::process_response($response, $data);
        }catch (\Throwable $e){
            self::handleFailedTransaction($data['transaction_id'], $data);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ]);

        }
    }

    private static function process_electricity_response(array|string $response, array $data, string $reference): JsonResponse
    {
        $response_array = is_array($response) ? $response : (json_decode($response, true) ?? []);

        BillLogger::log("logged response", ['data' => $response_array]);

        $user = Auth::user();
        $charges = self::getServiceCharges($data);
        $amount = $data['amount'] ?? 0;
        $total = $amount + $charges;

        // 1. Strict Malformed Checkx
        // We check for 'status' because your electricity provider uses that as the primary key
        if (empty($response_array) || !isset($response_array['status'])) {
            self::handleFailedTransaction($data['transaction_id'], $data, 'Malformed Provider Response');
            return response()->json([
                'status' => false,
                'message' => 'Invalid or malformed provider response. Please try again later.'
            ], 500);
        }

        // Capture token if it exists (Electricity specific)
        $token = $response_array['data']['token'] ?? $response_array['token'] ?? null;

        switch ($response_array['status']) {
            case 'success':
                // Double check: If status is success but success flag is false, treat as failure
                if (isset($response_array['success']) && $response_array['success'] === false) {
                    return self::handleExplicitFailure($data, $response_array, $user);
                }

                $update_data = [
                    'status' => 'successful',
                    'provider_response' => $response_array,
                    'response_code' => $response_array['responseCode'] ?? null,
                    'token' => $token // Make sure you store the meter token!
                ];
                TransactionLog::update_9psb_info($data['transaction_id'], $update_data, $reference);

                $msg = $token ? "Successful. Token: $token" : "Payment of ₦" . number_format($total, 2) . " was successful.";
                self::sendPushNotification($user, 'Electricity Top-up Successful', $msg);

                return response()->json([
                    'status' => true,
                    'message' => $response_array['message'] ?? 'Transaction successful',
                    'token' => $token,
                    'data' => $response_array['data'] ?? []
                ]);

            case 'pending':
                TransactionLog::update_9psb_info($data['transaction_id'], [
                    'status' => 'pending',
                    'provider_response' => $response_array,
                ], $reference);

                // Attempt immediate verification
                if (!empty($response_array['data']['transactionReference'])) {
                    $verification = self::verifyTransactionStatus($response_array['data']['transactionReference']);

                    if (($verification['status'] ?? false) === true) {
                        // Recursive call or manual update - Manual is safer here

                        return self::process_electricity_response($verification, $data, $reference);
                    } elseif (($verification['transactionStatus'] ?? '') === 'failed') {
                        return self::handleExplicitFailure($data, $verification, $user);
                    }
                }

                return response()->json([
                    'status' => true,
                    'message' => 'Your transaction is currently being processed',
                    'pending' => true
                ]);

            case 'failed':
            default:
                return self::handleExplicitFailure($data, $response_array, $user);
        }
    }

    /**
     * Helper to keep the main function clean
     */
    private static function handleExplicitFailure($data, $response, $user): JsonResponse
    {
        self::handleFailedTransaction($data['transaction_id'], $data, $response);

        self::sendPushNotification(
            $user,
            'Transaction Failed',
            "Electricity payment of ₦" . number_format($data['amount'], 2) . " failed"
        );

        return response()->json([
            'status' => false,
            'message' => $response['message'] ?? 'Transaction failed',
            'data' => $response['data'] ?? []
        ]);
    }

    private static function process_response(array|string $response, array $data): JsonResponse
    {
        $response_array = is_array($response) ? $response : (json_decode($response, true) ?? []);
        $user = Auth::user();

        $safeHavenRef = $response_array['data']['reference'] ?? 'NO_REF_RETURNED';

        $statusCode = (int) ($response_array['statusCode'] ?? 500);
        $innerData = $response_array['data'] ?? [];
        $transactionStatus = $innerData['status'] ?? 'failed';

        // 2. Handle Success
        if ($statusCode === 200 && $transactionStatus === 'successful') {
            $update_data = [
                'status' => 'successful',
                'provider_response' => $response_array,
                'response_code' => $statusCode
            ];

            TransactionLog::update_9psb_info($data['transaction_id'], $update_data, $safeHavenRef);

            self::sendPushNotification($user, 'Transaction Successful', "Airtime purchase was successful.");

            return response()->json([
                'status' => true,
                'message' => $response_array['message'] ?? 'Successful',
                'data' => $innerData
            ]);
        }

        // 3. Handle Pending
        if ($transactionStatus === 'pending' || $transactionStatus === 'processing') {
            TransactionLog::update_9psb_info($data['transaction_id'], [
                'status' => 'pending',
                'provider_response' => $response_array
            ], $safeHavenRef);

            return response()->json([
                'status' => true,
                'message' => 'Transaction is pending.',
                'pending' => true
            ]);
        }

        // 4. Handle Failure
        self::handleFailedTransaction($data['transaction_id'], $data, $response_array);

        return response()->json([
            'status' => false,
            'message' => $response_array['message'] ?? 'Transaction failed',
            'data' => $innerData
        ]);
    }
        private static function handleFailedTransaction($transactionId, $data, $reason = null): void
        {
            DB::transaction(function () use ($transactionId, $data, $reason) {

                $transaction = TransactionLog::with(['user', 'wallet'])
                    ->lockForUpdate()
                    ->find($transactionId);

                if (!$transaction) {
                    BillLogger::error('Transaction not found for reversal', [
                        'transaction_id' => $transactionId
                    ]);
                    return;
                }

                if (in_array($transaction->status, ['failed', 'refunded', 'successful'])) {
                    return;
                }

                $wallet = $transaction->wallet;
                $user   = $transaction->user;
                $amount = (float) $data['amount'];

                if (!$wallet || !$user) {
                    throw new \Exception('Wallet or user missing during reversal');
                }

                $balanceBefore = $wallet->amount;

                self::creditUserWallet($user, $amount, $transaction);

                $balanceAfter = $wallet->fresh()->amount;
                $transaction->update([
                    'status'         => 'failed',
                    'amount_before'  => $balanceBefore,
                    'amount_after'   => $balanceAfter,
                    'provider_response' => $reason,
                    'transaction_reference' => $transaction->transaction_reference, // keep existing value
                ]);

                BillLogger::log('Vending transaction refunded', [
                    'transaction_id' => $transaction->id,
                    'refund_amount'  => $amount,
                ]);
            });

        }



    private static function creditUserWallet($user, $amount, $transaction): void
    {
        $wallet = $transaction->wallet;
        $wallet->increment('amount', $amount);

        BillLogger::log('User wallet credited', [
            'user_id' => $user->id,
            'amount' => $amount,
            'transaction_id' => $transaction->id
        ]);
    }


    /**
     * Record provider transaction profit for successful transactions
     *
     * @param array $response_array  The decoded provider API response
     * @param array $data            The original transaction data
     * @return void
     */
    private static function recordProviderProfit(array $response_array, array $data): void
    {
        try {
            $tx = $response_array['data'] ?? [];

            // Ensure transaction is successful
            if (
                empty($response_array['success']) ||
                $response_array['success'] !== true
            ) {
                return; // skip failed or pending transactions
            }

            // Calculate commission/profit
            $commission = (float) ($tx['commission'] ?? 0); // if provider provides it
            $amount = (float) ($tx['amount'] ?? $data['amount'] ?? 0);

            // 💡 Adjust profit logic if needed
            $profit = $commission; // you can add markup if applicable

            PlatformRevenue::create([
                'user_id'         => Auth::id(),
                'transaction_id'  => $data['transaction_id'] ?? null,
                'product_name'    => $tx['dataPlan'] ?? $tx['product_name'] ?? '',
                'type'            => $tx['network'] ?? $tx['type'] ?? '',
                'status'          => 'successful',
                'amount'          => $amount,
                'unit_price'      => (float) ($tx['unit_price'] ?? 0),
                'commission'      => $commission,
                'profit'          => $profit,
                'platform'        => 'provider', // new provider
                'unique_element'  => $tx['recipient'] ?? null,
                'channel'         => $tx['channel'] ?? null,
                'response_code'   => $response_array['responseCode'] ?? null,
                'transaction_date'=> $response_array['transaction_date'] ?? now(),
                'raw_response'    => $response_array
            ]);

        } catch (\Exception $e) {
            BillLogger::error("Error recording provider profit", ['error' => $e->getMessage()]);
        }
    }

    public function getProductName(string $product): string
    {
        $parts = explode('-', $product);
        $carrier = $parts[0] ?? $product;
        return ucfirst(strtolower($carrier));
    }



    public static function generateRequestId(): string
    {
        $timestamp = Carbon::now('Africa/Lagos')->format('YmdHisv');
        $randomString = Str::upper(Str::random(6));
        return $timestamp . $randomString;
    }





    private static  function getServiceCharges($data)
    {
        $map = [
            'electricity_type' => 'electricity',
            'cable_type'       => 'tv',
            'waec_type'        => 'epin_waec',
            'jamb_type'        => 'epin_jamb',
            'giftcard'          => 'giftcard'
        ];

        foreach ($map as $requestKey => $chargeKey) {
            if (isset($data[$requestKey])) {
                return PaymentServiceCharges::get($chargeKey, 0);
            }
        }

        return request()->charges;
    }





    private static function sendPushNotification($user, string $title, string $message): void
    {
        if (!$user) return;

        try {
            $options = [
                'category' => 'transaction', // This prevents large image
            ];

            event(new PushNotificationEvent($user, $title, $message, $options));
            BillLogger::log("Push notification sent", ['user_id' => $user->id]);
        } catch (\Throwable $e) {
            BillLogger::error("Push notification failed", [
                'error' => Utility::getExceptionDetails($e),

            ]);
        }
    }
    /**
     * @throws \Exception
     */
    public function getAirtimeListTetsing($serviceId="61efaba1da92348f9dde5f6c")
    {
        $response = $this->authenticate('GET', "/vas/service/{$serviceId}/service-categories", []);
        return  response()->json($response);

    }



}
