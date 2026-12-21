<?php

namespace App\Services;

use App\Exceptions\APIException;
use App\Helpers\BillLogger;
use App\Helpers\Utility;
use App\Models\PaymentServiceCharges;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class VendingService {
    /**
     * Allowlisted bill/vending provider classes resolved lazily on demand.
     */
    public const PROVIDERS = [
        'vtpass'    => VtPassService::class,
        'safehaven' => SafeHavenBillService::class,
    ];

    private const INTERNAL_PROVIDERS = [
        'vtpass'    => VtPassService::class,
        'safehaven' => SafeHavenBillService::class,
        'reloadly'  => ReloadlyService::class,
    ];

    protected ActivityTracker $tracker;

    public function __construct()
    {
        // Zero eager provider instantiation — providers are resolved lazily via app($class).
        $this->tracker = new ActivityTracker();
    }

    public function getAirtimeList(): JsonResponse
    {

        $this->tracker->track('airtime_plan', "viewed available airtime plan", [
            "effective" => true,
        ]);
        return $this->processVendingList(
            'ACTIVE_AIRTIME_VENDING',
            'airtime',
            'getAirtimeList'
        );

    }

    public function getDataList(): JsonResponse
    {

        $this->tracker->track('data_plan', "viewed available data plan", [
            "effective" => true,
        ]);
        return $this->processVendingList(
            'ACTIVE_DATA_VENDING',
            'data',
            'getDataList'
        );
    }
    public function getBroadbandLists(): JsonResponse
    {

        $this->tracker->track('broad_band_list', "viewed available broad band list plan", [
            "effective" => true,
        ]);
        return $this->processVendingList(
            'ACTIVE_BROADBAND_VENDING',
            'broadband',
            'getBroadbandLists'
        );
    }
    public function getCableList(): JsonResponse
    {

        $this->tracker->track('cable_list', "viewed available cable plan", [
            "effective" => true,
        ]);
        return $this->processVendingList(
            'ACTIVE_CABLE_VENDING',
            'cable',
            'getCableList'
        );
    }
    public function getWaecList(): JsonResponse
    {
        $this->tracker->track('cable_list', "viewed waec services", [
            "effective" => true,
        ]);

        return $this->processVendingList(
            'ACTIVE_WAEC_VENDING',
            'waec',
            'getWaecList'
        );
    }
    public function getGiftcardList(): JsonResponse
    {

        $this->tracker->track('cable_list', "viewed gift card lis", [
            "effective" => true,
        ]);
        return $this->processVendingList(
            'ACTIVE_GIFTCARD_VENDING',
            'giftcard',
            'getGiftcardList'
        );
    }
    public function get_international_countries(): JsonResponse
    {
        $this->tracker->track('international_countries_airtime', "viewed list of international countries airtime", [
            "effective" => true,
        ]);
        return $this->processVendingList(
            'ACTIVE_INTERNATIONAL_AIRTIME',
            'international_airtime',
            'getInternationalCountries'
        );
    }
    public function jambServices(): JsonResponse
    {
        $this->tracker->track('jamb_list', "viewed list of jamb services", [
            "effective" => true,
        ]);

        return $this->processVendingList(
            'ACTIVE_JAMB_VENDING',
            'jamb',
            'jambServices'
        );
    }
    public function getElectricityList(): JsonResponse
    {
        return $this->processVendingList(
            'ACTIVE_ELECTRICITY_VENDING',
            'electricity',
            'getElectricityList'
        );
    }


    private function processVendingList(string $envKey, string $type, string $method, $param = null): JsonResponse
    {
        $active_vending = $this->preferredBillProvider($type);
        $service = $this->resolveVendingService($active_vending);

        if (!$service || !method_exists($service, $method)) {
            return response()->json([
                'status' => false,
                'message' => "Invalid {$type} vending provider or method"
            ], 400);
        }

        $reflection = new \ReflectionMethod($service, $method);
        if ($reflection->getNumberOfParameters() > 0 && $param !== null) {
            return $service->$method($param);
        }

        return $service->$method();
    }


    public function preferredBillProvider($type = null): string
    {
        if ($type === 'giftcard') {
            return 'reloadly';
        }

        $configured = strtolower((string) Settings::get('preferred_bill_provider', 'vtpass'));

        if (array_key_exists($configured, self::PROVIDERS)) {
            return $configured;
        }

        return 'vtpass';
    }



    public function getDataSubOption(): JsonResponse
    {
        $dataCode = request()->input('data_code');
        return $this->processVendingList(
            'ACTIVE_DATA_VENDING',
            'data',
            'getDataSubOption'
        );
    }

    public function getCableSubOption($type = null): JsonResponse
    {

        $dataCode = request()->input('type');
        $this->tracker->track('cable_sub_options', "viewed cable subscription options for provider: " . $dataCode, [
            "effective" => true,
            "data_code" => $dataCode,
            "provider" => $dataCode  # You might want to extract just the provider name
        ]);
        return $this->processVendingList(
            'ACTIVE_CABLE_VENDING',
            'cable',
            'getCableSubOption',
            $type
        );
    }
    public function getBroadbandListsOption($type = null): JsonResponse
    {

        $dataCode = request()->input('type');

        return $this->processVendingList(
            'ACTIVE_BROADBAND_VENDING',
            'broadband',
            'getBroadbandListsOption',
            $type
        );
    }

    public function getInternationalAirtimeOperators($type = null): JsonResponse
    {
        $operatorType = $type ?? request()->input('type');
        $this->tracker->track('international_airtime_operators', "viewed international airtime operators : " , [
            "effective" => true,
            "type" => $operatorType,
            "operator_type" => $operatorType,
            "action" => "view_operators"
        ]);
        return $this->processVendingList(
            'ACTIVE_INTERNATIONAL_AIRTIME',
            'international_airtime',
            'getInternationalAirtimeOperators',
            $type
        );
    }
    public function getInternationalAirtimeVariation($type = null): JsonResponse
    {
        $variationType = $type ?? request()->input('type');


        return $this->processVendingList(
            'ACTIVE_INTERNATIONAL_AIRTIME',
            'international_airtime',
            'getInternationalAirtimeVariation',
            $type
        );
    }
    public function getInternationalAirtimeProductTypes($type = null): JsonResponse
    {

        $productType = $type ?? request()->input('type');

        $this->tracker->track('international_airtime_product_types', "viewed international airtime product types for type: " . ($productType ?? 'all'), [
            "effective" => true,
            "type" => $productType,
            "product_type" => $productType,
            "action" => "view_product_types"
        ]);

        return $this->processVendingList(
            'ACTIVE_INTERNATIONAL_AIRTIME',
            'international_airtime',
            'getInternationalAirtimeProductTypes',
            $type
        );
    }
    public function getJambSubOption($type = null): JsonResponse
    {
        $jambType = $type ?? request()->input('type');
        $this->tracker->track('jamb_subscription_options', "viewed JAMB subscription options for type: " . ($jambType ?? 'all'), [
            "effective" => true,
            "type" => $jambType,
            "jamb_type" => $jambType,
            "action" => "view_jamb_options"
        ]);

        return $this->processVendingList(
            'ACTIVE_JAMB_VENDING',
            'jamb',
            'getJambSubOption',
            $type
        );
    }
    public function getWaecSubOption($type = null): JsonResponse
    {

        $waec = $type ?? request()->input('type');
        $this->tracker->track('waec_subscription_options', "viewed WAEC subscription options for type: " . ($waec ?? 'all'), [
            "effective" => true,
            "type" => $waec,
            "jamb_type" => $waec,
            "action" => "view_jamb_options"
        ]);

        return $this->processVendingList(
            'ACTIVE_WAEC_VENDING',
            'waec',
            'getWaecSubOption',
            $type
        );
    }
    public function getElectricitySubOption($type = null): JsonResponse
    {

        return $this->processVendingList(
            'ACTIVE_ELECTRICITY_VENDING',
            'cable',
            'getElectricitySubOption',
            $type
        );
    }

    public function verifyCable($param = null): JsonResponse
    {


        return $this->processVendingList(
            'ACTIVE_CABLE_VENDING',
            'cable',
            'verifyCable',
            $param
        );
    }
    public function verifyJamb($param = null): JsonResponse
    {
        $this->tracker->track(
            'verify_jamb_data',
            "Verify JAMB details for: " . (is_array($param) ? json_encode($param) : ($param ?? 'all')),
            [
                "effective" => true,
                "action" => "view_jamb_options"
            ]
        );

        return $this->processVendingList(
            'ACTIVE_JAMB_VENDING',
            'jamb',
            'verifyJamb',
            $param
        );
    }

    public function verifyElectricity($param = null): JsonResponse
    {

        $this->tracker->track('verify_electricity_request', "Verify electricity details  for : " . (json_encode($param) ?? 'all'), [
            "effective" => true,
        ]);
        return $this->processVendingList(
            'ACTIVE_ELECTRICITY_VENDING',
            'electricity',
            'verifyElectricity',
            $param
        );
    }
    public function verifyBroadbandSmile($param = null): JsonResponse
    {

        $this->tracker->track('verify_broadband_smile', "Verify broad band details  for : " . ($param ?? 'all'), [
            "effective" => true,
        ]);

        return $this->processVendingList(
            'ACTIVE_BROADBAND_VENDING',
            'braodband',
            'verifyBroadbandSmile',
            $param
        );
    }


    public function resolveVendingService(string $providerKey): ?object
    {
        $key = strtolower(trim($providerKey));
        $class = self::INTERNAL_PROVIDERS[$key] ?? null;

        if ($class === null) {
            return null;
        }

        return app($class);
    }

    private function processVendingRequest(array $data, string $type, string $envKey, string $method): JsonResponse
    {
        $active_vending =  $this->preferredBillProvider();
        $data['provider'] = $active_vending;
        $result = self::validateAndProcessVending($data, $type);
        if (!$result['status']) {
            return response()->json($result);
        }

        $validated_payload = $result['data'];

        $service = $this->resolveVendingService($active_vending);
        if ($service && method_exists($service, $method)) {
            return $service->$method($validated_payload);
        }

        return response()->json([
            'status' => false,
            'message' => 'Invalid ' . ucfirst($type) . ' vending provider or method'
        ], 400);
    }


    public function buyAirtime($data): JsonResponse
    {

        return $this->processVendingRequest(
            $data,
            "airtime",
            "ACTIVE_AIRTIME_VENDING",
            "buyAirtime"
        );
    }


    public function buyWaecDirect($data): JsonResponse
    {
        $this->tracker->track(
            'purchase_waec_direct',
            "processioning to purchase  WAEC result pin(s) worth ₦" . number_format($data['amount'] ?? 0),
            [
                "quantity" => $data['quantity'] ?? 1,
                "effective" => true,
            ]
        );

        return $this->processVendingRequest(
            $data,
            "waec",
            "ACTIVE_WAEC_VENDING",
            'buyWaecDirect'
        );
    }
    public function buyCable($data): JsonResponse
    {
        return $this->processVendingRequest(
            $data,
            "cable",
            "ACTIVE_CABLE_VENDING",
            'buyCable'
        );
    }

    public function buyElectricity($data): JsonResponse
    {

        $this->tracker->track(
            'purchase_electricity',
            "processing to purchase ₦" . number_format($data['amount']) . " electricity for meter: " . ($data['meter_number'] ?? 'N/A')
            . " (" . strtoupper(str_replace('-', ' ', $data['electricity_type'] ?? '')) . ", " . ($data['variation_code'] ?? 'N/A') . ")",
            [
                "phone" => $data['phone_number'] ?? null,
                "meter_number" => $data['meter_number'] ?? null,
                "variation_code" => $data['variation_code'] ?? null,
                "electricity_type" => $data['electricity_type'] ?? null,
                "effective" => true,
            ]
        );

        return $this->processVendingRequest(
            $data,
            "electricity",
            "ACTIVE_ELECTRICITY_VENDING",
            'buyElectricity'
        );
    }

    public function buyData($data): JsonResponse
    {
        return $this->processVendingRequest(
            $data,
            "data",
            "ACTIVE_DATA_VENDING",
            'buyData'
        );
    }
    public function buyInternationalAirtime($data): JsonResponse
    {

        return $this->processVendingRequest(
            $data,
            "international_airtime",
            "ACTIVE_INTERNATIONAL_AIRTIME",
            'buyInternationalAirtime'
        );
    }
    public function buyJamb($data): JsonResponse
    {


        return $this->processVendingRequest(
            $data,
            "jamb",
            "ACTIVE_JAMB_VENDING",
            'buyJamb'
        );
    }
    public function buyBroadbandSpectranent($data): JsonResponse
    {
        return $this->processVendingRequest(
            $data,
            "broadband",
            "ACTIVE_BROADBAND_VENDING",
            'buyBroadbandSpectranent'
        );
    }
    public function buyBroadbandSmile($data): JsonResponse
    {

        $this->tracker->track(
            'purchase_broadband_smile',
            "processing to purchase ₦" . number_format($data['amount']) . " Smile Broadband plan (" . ($data['variation_code'] ?? 'N/A') . ") for account: " . ($data['account_id'] ?? 'N/A'),
            [
                "phone" => $data['phone_number'] ?? null,
                "account_id" => $data['account_id'] ?? null,
                "variation_code" => $data['variation_code'] ?? null,
                "effective" => true,
            ]
        );

        return $this->processVendingRequest(
            $data,
            "broadband",
            "ACTIVE_BROADBAND_VENDING",
            'buyBroadbandSmile'
        );
    }
    public function buyGiftcard($data): JsonResponse
    {
        return $this->processVendingRequest(
            $data,
            "giftcard",
            "ACTIVE_GIFTCARD_VENDING",
            'buyGiftcard'
        );
    }



    private static function getServiceCharges($data)
    {
        #  map vending type VALUES to charge types
        $vendingMap = [
            'giftcard'             => 'giftcard',
            'international_airtime'=> 'international_airtime',
        ];

        if (isset($data['vending_type'])) {
            $vType = $data['vending_type'];

            if (isset($vendingMap[$vType])) {
                return PaymentServiceCharges::get($vendingMap[$vType], 0);
            }
        }

        # other charge types based on specific keys
        $map = [
            'electricity_type' => 'electricity',
            'cable_type'       => 'tv',
            'waec_type'        => 'epin_waec',
            'jamb_type'        => 'epin_jamb',
        ];

        foreach ($map as $requestKey => $chargeKey) {
            if (isset($data[$requestKey])) {
                return PaymentServiceCharges::get($chargeKey, 0);
            }
        }

        $reqCharges = request()->charges ?? 0;
        return (is_numeric($reqCharges) && (float) $reqCharges > 0) ? (float) $reqCharges : 0;
    }



    /**
     * @throws \Exception
     */
    private static function process_vending(array $data): array
    {
        $user = Auth::user();
        $key  = request()->attributes->get('idempotency_key');

        return Utility::executeWithWalletLock(function () use ($data, $user, $key) {

            # 0. User-scoped DB idempotency guard inside the wallet lock
            if (!empty($key)) {
                $existingTx = TransactionLog::where('user_id', $user->id)
                    ->where('idempotency_key', $key)
                    ->first();
                if ($existingTx) {
                    return [
                        'status'  => false,
                        'message' => 'Duplicate transaction detected.',
                    ];
                }
            }

            # 1. Validate and compute exact NGN total upfront (before any external API call).
            $rawOriginal = (string) ($data['amount'] ?? '0');
            if (!preg_match('/^\d+(\.\d{1,2})?$/', trim($rawOriginal)) || bccomp($rawOriginal, '0', 2) <= 0) {
                return [
                    'status'  => false,
                    'message' => 'Invalid vending amount.',
                ];
            }

            $amountOriginal = bcadd($rawOriginal, '0', 2);
            $rawCharges     = (string) self::getServiceCharges($data);
            $charges        = (is_numeric($rawCharges) && bccomp($rawCharges, '0', 2) > 0) ? bcadd($rawCharges, '0', 2) : '0.00';

            if (($data['vending_type'] ?? null) === 'giftcard') {
                $dollarRate              = (string) Utility::getConversionRate();
                $amountNGN               = bcmul($amountOriginal, $dollarRate, 2);
                $data['amount_giftcard'] = $amountNGN;
            } else {
                $amountNGN = $amountOriginal;
            }

            $total = bcadd($amountNGN, $charges, 2);

            # 1B. Enforce account restriction, ban, locked wallet, new-device, and daily limits
            [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, (float) $total);
            if (!$limitOk) {
                return [
                    'status'  => false,
                    'message' => $limitMessage,
                ];
            }

           # 2. Quick pre-check on local wallet before hitting SafeHaven API.
            $localWallet = Wallet::where('user_id', $user->id)->first();
            if (!$localWallet) {
                return [
                    'status'  => false,
                    'message' => 'Wallet not found',
                ];
            }

            if (bccomp(bcadd((string) $localWallet->amount, '0', 2), $total, 2) < 0) {
                return [
                    'status'  => false,
                    'message' => 'Insufficient balance',
                ];
            }


            // 1. Block ONLY if the user has a confirmed open financial discrepancy
            if ($user->hasOpenDiscrepancy()) {
                BillLogger::warning("[VENDING] Blocked: User {$user->id} has an open financial discrepancy.", [
                    'correlation_id' => $key,
                ]);

                return [
                    'status'  => false,
                    'message' => 'Your account is temporarily unavailable for bill payments. Please contact our support team to resolve this.',
                ];
            }

            $isAutoSweepEnabled = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
            $preferredProvider  = Settings::get('preferred_provider');
            $settlementService  = app(\App\Services\SafeHavenSettlementService::class);

           # 3. ONLY check individual SafeHaven sub-account balance when auto-sweep is OFF AND provider is SafeHaven.
           #    When auto-sweep is ON, deposits already moved into the master pool account.
            if (!$isAutoSweepEnabled && $preferredProvider === 'safehaven') {
                $virtualAccount = $user->provider_virtual_accounts()
                    ->where('provider', 'safehaven')
                    ->whereNotNull('account_number')
                    ->first();

                if (!$virtualAccount) {
                    BillLogger::warning("[VENDING] Blocked: User {$user->id} has no linked SafeHaven virtual account.", [
                        'correlation_id' => $key,
                    ]);

                    return [
                        'status'  => false,
                        'message' => 'Unable to verify your funding account. Please contact support.',
                    ];
                }

                $providerCheck = $settlementService->verifyVirtualAccountLiquidity($virtualAccount, $total);

                if (!($providerCheck['sufficient'] ?? false)) {
                    BillLogger::warning("[VENDING] Blocked due to SafeHaven liquidity check for user {$user->id}.", [
                        'correlation_id'   => $key,
                        'required_amount'  => $total,
                        'provider_balance' => $providerCheck['provider_balance'] ?? null,
                        'reason'           => $providerCheck['reason'] ?? 'unknown',
                    ]);

                    if (($providerCheck['reason'] ?? '') === 'insufficient_provider_balance') {
                        $settlementService->recordPreVendingDiscrepancy(
                            user: $user,
                            virtualAccountNumber: (string) $virtualAccount->account_number,
                            requiredAmount: $total,
                            providerBalance: (string) $providerCheck['provider_balance']
                        );
                    }

                    return [
                        'status'  => false,
                        'message' => $providerCheck['user_message'] ?? 'Insufficient balance in your funding account.',
                    ];
                }
            }

           # 4. Atomically lock wallet, re-verify local balance, deduct, and persist TransactionLog.
            $txResult = DB::transaction(function () use ($data, $user, $key, $amountOriginal, $charges, $total) {
                $wallet = Wallet::where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if (!$wallet) {
                    return [
                        'status'  => false,
                        'message' => 'Wallet not found',
                    ];
                }

                $currentBalance = bcadd((string) $wallet->amount, '0', 2);

                if (bccomp($currentBalance, $total, 2) < 0) {
                    return [
                        'status'  => false,
                        'message' => 'Insufficient balance',
                    ];
                }

                $newBalance     = bcsub($currentBalance, $total, 2);
                $wallet->amount = $newBalance;
                $wallet->save();

               # Generate description while $data['amount'] still holds $amountOriginal
                $data['description'] = self::getDescription($data);

                $data['amount']        = $amountOriginal;
                $data['amount_before'] = $currentBalance;
                $data['amount_after']  = $newBalance;
                $data['service_type']  = $data['vending_type'] ?? '';
                $data['provider']      = $data['provider'] ?? '';
                $data['channel']       = 'Internal';
                $data['charges']       = $charges;
                $data['type']          = 'debit';
                $data['wallet_id']     = $wallet->id;

                $transactionData        = TransactionLog::create_transaction($data);
                $data['transaction_id'] = $transactionData['transaction_id'];

                return [
                    'status'         => true,
                    'data'           => $data,
                    'transaction_id' => $data['transaction_id'],
                    'sweep_total'    => $total,
                ];
            });

            if (!($txResult['status'] ?? false)) {
                return $txResult;
            }



            return [
                'status' => true,
                'data'   => $txResult['data'],
            ];

        }, $data['vending_type'] ?? 'vending', $key);
    }

    public static function checkTransactionLimits(User $sender, float $amount): void
    {
        [$limitOk, $limitMessage] = TransactionLog::checkLimits($sender, $amount);
        if (!$limitOk) {
            throw new APIException($limitMessage, 403);


        }
    }


    private static function getDescription(array $data): string
    {
        $vendingType = $data['vending_type'] ?? '';

        $description  = request()->description ?? '';

       # Helper to turn 'international_airtime_provider' into 'International Airtime Provider'
        $formattedType = ucwords(str_replace('_', ' ', $vendingType));

        return match (strtolower($vendingType)) {
            'airtime' => empty($description) ? sprintf(
                'Airtime Top-Up — %s',
                $data['phone_number'] ?? 'N/A'
            ): $description,

            'data' => empty($description)
                ? sprintf(
                    'Data Bundle Purchase — %s',
                    $data['phone_number'] ?? 'N/A'
                )
                : $description,
            'waec', 'jamb', 'neco' => sprintf(
                '%s Exam PIN (%d unit%s)',
                strtoupper($data['waec_type'] ?? $vendingType),
                (int) ($data['quantity'] ?? 1),
                ((int) ($data['quantity'] ?? 1)) > 1 ? 's' : ''
            ),

            'giftcard' => sprintf(
                'Gift Card Purchase ($%s)',
                number_format((float) ($data['amount'] ?? 0), 2)
            ),

            default => sprintf(
                'Payment — %s',
                $formattedType ?: 'General Service'
            ),
        };
    }

    private static function validateAndProcessVending(array $data, string $type): array
    {
        $data['vending_type'] = $type;
        $validate_order = self::process_vending($data);
        if (!$validate_order['status']) {
            return [
                'status' => false,
                'message' => $validate_order['message']
            ];
        }
        return [
            'status' => true,
            'data' => $validate_order['data']
        ];
    }



}
