<?php

namespace App\Services;

use App\Helpers\Utility;
use App\Helpers\VirtualLogger;
use App\Jobs\ProcessSafeHavenNgnRevenueSweepJob;
use App\Jobs\ProcessStrowalletUsdRevenueSweepJob;
use App\Models\Admin;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\UsdtWallet;
use App\Models\User;
use App\Models\UserVirtualCard;
use App\Models\VirtualCard;
use App\Models\VirtualCardDeletionRequest;
use App\Models\Wallet;
use App\Notifications\StrowalletKycRejectedNotification;
use App\Notifications\VirtualCardDeletionNotification;
use App\Traits\HasAddressVerification;
use App\Traits\StrowalletMockedResponse;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;


class StrollWalletService
{

 use HasAddressVerification, StrowalletMockedResponse;

    protected $baseUrl;
    public $publicKey;
    public StrollWalletSettlementService $revenue;

    public function __construct(StrollWalletSettlementService $revenue)
    {
        $this->baseUrl = config('services.ziropay.base_url', 'https://ziiropay.com/api');
        $this->publicKey = config('services.ziropay.public_key');

        $this->revenue = $revenue;
    }




    /**
     * Dedicated method to terminate a Strowallet virtual card
     * and mark its DB record as terminated.
     */
    public function processDeletion(string $cardId): array
    {
        try {
            #  1. Locate local card record
            $card = UserVirtualCard::where('id', $cardId)->first();

            if (!$card) {
                return [
                    'success'     => false,
                    'message'     => 'Virtual card record not found.',
                    'data'        => [],
                    'status_code' => 404,
                ];
            }

            #  2. Prevent re-terminating an already terminated card
            if ($card->card_status === 'terminated') {
                return [
                    'success'     => true,
                    'message'     => 'Card is already terminated.',
                    'data'        => [
                        'card_id' => $cardId,
                        'status'  => 'terminated',
                    ],
                    'status_code' => 200,
                ];
            }

            #  3. Build Strowallet OpenAPI termination endpoint URL
            $payload = [
                'card_id'    => $cardId,
                'public_key' => $this->publicKey,
            ];

            if (($mode = $this->getStrowalletMode()) !== null) {
                $payload['mode'] = $mode;
            }

            $endpoint = '/bitvcard/cards/terminate?' . http_build_query($payload);

            #  4. Send API POST request
            $response = $this->makeApiCall($endpoint, [], 'POST');

            VirtualLogger::log('[STROWALLET-TERMINATE] Raw Response', [
                'card_id'  => $cardId,
                'response' => $response,
            ]);

            if (empty($response['success']) || $response['success'] === false) {
                return [
                    'success'     => false,
                    'message'     => $response['message'] ?? 'Provider failed to initiate card termination.',
                    'data'        => $response,
                    'status_code' => 400,
                ];
            }

            #  5. Update local DB columns (card_status & status) to 'terminated'
            $currentApiResponse = is_array($card->api_response)
                ? $card->api_response
                : (json_decode($card->api_response ?? '[]', true) ?? []);

            $card->update([
                'card_status'  => 'terminated',
                'status'       => 'terminated',
                'api_response' => array_merge($currentApiResponse, [
                    'terminated_at'             => now()->toDateTimeString(),
                    'last_termination_response' => $response,
                ]),
            ]);

            VirtualLogger::log("[STROWALLET-TERMINATE] Card #{$cardId} status updated to TERMINATED in DB.");

            return [
                'success'     => true,
                'message'     => $response['message'] ?? 'Card termination request initiated successfully.',
                'data'        => [
                    'card_id'     => $cardId,
                    'card_status' => 'terminated',
                    'status'      => 'terminated',
                ],
                'status_code' => 200,
            ];

        } catch (\Exception $e) {
            VirtualLogger::error('Error executing dedicated card termination: ' . $e->getMessage());

            return [
                'success'     => false,
                'message'     => $e->getMessage(),
                'data'        => [],
                'status_code' => 500,
            ];
        }
    }

    /**
     * Send notifications to all super admins
     */
    private function notifyAdmins($data): void
    {
        try {
            $admins = Admin::getSuperAdmin();
            $user = $data['user'];

            if ($admins->count() > 0) {
                Notification::send($admins, new VirtualCardDeletionNotification($data));

                VirtualLogger::log("Virtual card deletion notifications sent to {$admins->count()} admins for user: {$user->id}");
            } else {
                VirtualLogger::error("No active admins found to notify about virtual card deletion request for user: {$user->id}");
            }
        } catch (\Exception $e) {
            VirtualLogger::error("Failed to send virtual card deletion notifications: " . $e->getMessage());
        }
    }


    public function createAccount(): array
    {
        $user = Auth::user();

        try {
            DB::beginTransaction();

            $existingAccount = $this->getExistingStrowalletAccount($user);
            if ($existingAccount) {
                DB::rollBack();
                return $existingAccount;
            }

            # 1. Initiate Card KYC Payload
            $kycResponse = $this->getCardKycPayload($user);

            # 2. Outer Network/API Error Handling
            if (($kycResponse['success'] ?? false) === false) {
                DB::rollBack();
                VirtualLogger::log('[STROWALLET-CREATE] Initial KYC payload returned success = false', ['response' => $kycResponse]);
                return [
                    'success'     => false,
                    'message'     => $kycResponse['message'] ?? 'KYC submission failed.',
                    'data'        => $kycResponse['data'] ?? [],
                    'status_code' => 400
                ];
            }

            VirtualLogger::log('[STROWALLET-CREATE] Strowallet card KYC payload success', ['response' => $kycResponse]);

          #  Deep extraction to safely find customer_id across different provider wrappers
            $responseData = $kycResponse['data']['data'] ?? ($kycResponse['data'] ?? []);

          #  If $responseData is wrapped inside another 'data' key
            if (isset($responseData['data']) && is_array($responseData['data'])) {
                $responseData = $responseData['data'];
            }

            $providerCustomerId = $responseData['customer_id']
                ?? ($kycResponse['data']['customer_id'] ?? '');

            if (empty($providerCustomerId)) {
                DB::rollBack();
                VirtualLogger::log('[STROWALLET-CREATE] Provider customer_id empty. Rolling back.', ['extracted_data' => $responseData]);
                return [
                    'success'     => false,
                    'message'     => 'Provider customer ID not received in response.',
                    'status_code' => 400
                ];
            }

            # 3. ALWAYS FETCH LIVE KYC STATUS FROM PROVIDER ENDPOINT
            VirtualLogger::log('[STROWALLET-CREATE] Calling checkStrowalletKycStatus...', ['email' => $user->email]);

            $detailedStatus = $this->checkStrowalletKycStatus($user->email);

            $effectiveStatus = strtolower(
                !empty($detailedStatus['status']) && $detailedStatus['status'] !== 'unknown'
                    ? $detailedStatus['status']
                    : ($responseData['status'] ?? 'pending')
            );

            VirtualLogger::log('[STROWALLET-CREATE] Live KYC status resolved', [
                'email'            => $user->email,
                'effective_status' => $effectiveStatus,
                'details'          => $detailedStatus
            ]);

            $kycPayloadData = $this->getUserDocumentDetails($user);

            # 4. REJECTION / FAILURE HANDLING
            if (in_array($effectiveStatus, ['rejected', 'failed'])) {

                $failureReason = $detailedStatus['failure_reason']
                    ?? ($responseData['response']['data']['reason'] ?? null)
                    ?? 'Verification rejected by provider.';

                $verificationLink = $detailedStatus['verification_link']
                    ?? ($responseData['response']['data']['verificationLink'] ?? null);

              #  Save user virtual card record with 'rejected' status
                $virtualCard = $this->saveUserVirtualData(
                    $kycPayloadData,
                    $user,
                    $providerCustomerId,
                    array_merge($responseData, [
                        'card_status'       => 'rejected',
                        'status'            => 'rejected',
                        'failure_reason'    => $failureReason,
                        'verification_link' => $verificationLink,
                        'last_status_details' => $detailedStatus['raw'] ?? [],
                    ])
                );

                DB::commit();

              #  Dispatch notification
                $user->notify(new StrowalletKycRejectedNotification(
                    $failureReason,
                    $verificationLink
                ));

                VirtualLogger::log('[STROWALLET-CREATE] Notification sent & account saved as REJECTED', [
                    'user_id' => $user->id,
                    'reason' => $failureReason
                ]);

                return [
                    'success'     => false,
                    'message'     => "KYC Verification Rejected: {$failureReason}",
                    'data'        => [
                        'customer_id'       => $providerCustomerId,
                        'kyc_status'        => 'rejected',
                        'failure_reason'    => $failureReason,
                        'verification_link' => $verificationLink,
                        'customer'          => $virtualCard,
                    ],
                    'status_code' => 422
                ];
            }

            # 5. SUCCESS / PENDING PATH
            $virtualCard = $this->saveUserVirtualData(
                $kycPayloadData,
                $user,
                $providerCustomerId,
                array_merge($responseData, [
                    'card_status' => $effectiveStatus,
                    'status'      => $effectiveStatus === 'approved' ? 'active' : 'pending',
                ])
            );

            DB::commit();

            return [
                'success' => true,
                'message' => $kycResponse['message'] ?? 'Strowallet account created successfully.',
                'data'    => [
                    'customer'   => $virtualCard,
                    'kyc_status' => $effectiveStatus,
                ]
            ];

        } catch (\Exception $e) {
            DB::rollBack();
            VirtualLogger::log('Error creating Strowallet card user or card', ['error' => Utility::getExceptionDetails($e)]);

            return [
                'success'     => false,
                'message'     => $e->getMessage(),
                'status_code' => 500
            ];
        }
    }

    /**
     * Query Strowallet KYC status endpoint to fetch detailed failure reasons & Sumsub links.
     */


    public function checkStrowalletKycStatus(string $email): array
    {
        try {
            $publicKey = config('services.ziropay.public_key');
            $baseUrl   = config('services.ziropay.base_url');

            $response = Http::timeout(30)
                ->get("{$baseUrl}/bitvcard/cardkycstatus?", [
                    'public_key' => $publicKey,
                    'email'      => $email,
                ]);

            VirtualLogger::log('[STROWALLET-KYC-STATUS] Raw HTTP Response', [
                'status_code' => $response->status(),
                'body'        => $response->json()
            ]);

            if ($response->successful()) {
                $body = $response->json();
                $data = $body['data'] ?? [];

              #  Un-nest response payload safely
                $nestedData = $data['response']['data']
                    ?? ($data['response'] ?? []);

                $status = $data['status']
                    ?? ($nestedData['status'] ?? 'unknown');

              #  1. Resolve Verification Link (checking all possible keys)
                $verificationLink = $nestedData['verification_link']
                    ?? ($nestedData['verificationLink'] ?? null)
                    ?? ($data['completion_link'] ?? null)
                    ?? ($data['verification_link'] ?? null);

              #  2. Resolve Expiration Timestamp
                $expiresAt = $nestedData['verification_link_expires_at']
                    ?? ($nestedData['verificationLinkExpiresAt'] ?? null);

              #  3. Resolve Real Failure Reason (Filtering out generic success messages)
                $rawFailureReason = $data['failure_reason'] ?? null;

              #  Ignore generic messages like "Card KYC initiated successfully"
                if (!empty($rawFailureReason) && str_contains(strtolower($rawFailureReason), 'initiated successfully')) {
                    $rawFailureReason = null;
                }

                $failureReason = $rawFailureReason
                    ?? ($nestedData['rejectionDetails'][0]['message'] ?? null)
                    ?? ($nestedData['reason'] ?? null)
                    ?? 'Identity verification was rejected by provider.';

                return [
                    'status'            => $status,
                    'failure_reason'    => $failureReason,
                    'verification_link' => $verificationLink,
                    'expires_at'        => $expiresAt,
                    'customer_id'       => $data['customer_id'] ?? null,
                    'raw'               => $body,
                ];
            }
        } catch (\Throwable $e) {
            VirtualLogger::log('[STROWALLET-KYC-STATUS] Exception in checkStrowalletKycStatus', [
                'email' => $email,
                'error' => $e->getMessage()
            ]);
        }

        return [
            'status'            => 'unknown',
            'failure_reason'    => null,
            'verification_link' => null,
            'expires_at'        => null,
            'customer_id'       => null,
            'raw'               => [],
        ];
    }


    public function getCardKycPayload(User $user): array
    {
        $kyc = $user->kyc;
        $document = $this->getUserDocumentDetails($user);

        // 1. Guard against invalid date of birth
        $dobRaw = $kyc->dob ?? null;
        if (empty($dobRaw) || strtotime($dobRaw) === false) {
            return [
                'success' => false,
                'message' => 'A valid date of birth is required for KYC submission.',
                'data'    => [],
            ];
        }

        $formattedDob = date('Y-m-d', strtotime($dobRaw));

        // 2. Format phone number
        $cleanPhone = preg_replace('/[^0-9]/', '', $user->phone ?? '');
        $nationalNumber = str_starts_with($cleanPhone, '234')
            ? substr($cleanPhone, 3)
            : ltrim($cleanPhone, '0');

        // 3. Map ID type
        $rawIdType = strtolower($document['idType'] ?? '');
        $idType = match (true) {
            str_contains($rawIdType, 'passport') => 'passport',
            str_contains($rawIdType, 'nin')      => 'nin',
            str_contains($rawIdType, 'bvn')      => 'bvn',
            str_contains($rawIdType, 'driver')   => 'drivers_license',
            str_contains($rawIdType, 'voter')    => 'voters_card',
            default                              => 'nin',
        };

        // 4. Load and encode the ID image
        $imageBase64 = '';
        if (!empty($kyc->id_image_url)) {
            $imagePath = public_path($kyc->id_image_url);
            if (file_exists($imagePath) && is_file($imagePath)) {
                $rawBytes = file_get_contents($imagePath);
                if ($rawBytes !== false) {
                    $imageBase64 = base64_encode($rawBytes);
                }
            }
        }

        $imageBase64 = preg_replace('#^data:image/\w+;base64,#i', '', $imageBase64);
        $imageBase64 = str_replace(["\r", "\n", ' '], '', $imageBase64);

        if (empty($imageBase64)) {
            return [
                'success' => false,
                'message' => 'ID image is missing or invalid. Please upload a clear ID document.',
                'data'    => [],
            ];
        }

        // 5. Build payload
        $payload = [
            'first_name'              => trim($user->first_name),
            'last_name'               => trim($user->last_name),
            'id_number'               => trim($document['idNumber'] ?? ''),
            'email'                   => trim($user->email),
            'phone_number'            => $nationalNumber,
            'date_of_birth'           => $formattedDob,
            'dial_code'               => '+234',
            'id_front_image'          => $imageBase64,
            'line1'                   => trim($document['line1'] ?? ''),
            'postal_code'             => trim($document['zipCode'] ?? '100001'),
            'city'                    => trim($document['city'] ?? 'Lagos'),
            'state'                   => trim($document['state'] ?? 'Lagos'),
            'country'                 => 'NGA',
            'id_type'                 => $idType,
            'occupation'              => trim($kyc->occupation ?? 'Self Employed'),
            'employment_status'       => trim($kyc->employment_status ?? 'self_employed'),
            'account_purpose'         => trim($kyc->account_purpose ?? 'personal_transactions'),
            'annual_salary'           => (string) ($kyc->annual_salary ?? '1000000'),
            'expected_monthly_volume' => (string) ($kyc->expected_monthly_volume ?? '500000'),
            'place_of_birth'          => trim($kyc->place_of_birth ?? $document['state'] ?? 'Lagos'),
        ];

        if (($mode = $this->getStrowalletMode()) !== null) {
            $payload['mode'] = $mode;
        }

        VirtualLogger::log('Unified Card creation payload', [
            'payload' => array_merge($payload, ['id_front_image' => '[REDACTED]']),
        ]);

        $endpoint = '/bitvcard/cardkyc?' . http_build_query([
                'public_key' => trim($this->publicKey),
            ]);

        $response = $this->makeApiCall($endpoint, $payload, 'POST');

        VirtualLogger::log('Unified Card creation response', $response);

        $responseData = $response['data']['data'] ?? ($response['data'] ?? []);

        // 1. Check HTTP level failure
        if (($response['success'] ?? false) === false) {
            return [
                'success' => false,
                'message' => $response['message'] ?? 'KYC API call failed.',
                'data'    => $responseData,
            ];
        }

        // 2. Check Provider Inner Success Flag
        $providerSuccess = $response['data']['success'] ?? true;
        $providerMessage = $response['data']['message'] ?? $response['message'] ?? 'KYC processing error.';

        if ($providerSuccess === false || $providerSuccess === 'false') {
            return [
                'success' => false,
                'message' => $providerMessage,
                'data'    => $responseData,
            ];
        }

        return [
            'success' => true,
            'message' => $providerMessage,
            'data'    => $responseData,
        ];
    }



    /**
     * @throws LockTimeoutException
     */

    public function createCard($data): array
    {
        $user = Auth::user();

        $idempotencyKey = request()->attributes->get('idempotency_key');
        return Utility::executeWithWalletLock(function () use ($user, $data, $idempotencyKey) {

            $wallet = $user->wallet()->first();
            $usdtWallet = $user->usdtWallet()->first();

            if (!$wallet) {
                return [
                    'success' => false,
                    'message' => 'Wallet not found',
                    'data' => [],
                    'status_code' => 404
                ];
            }

            $walletDebitType = $data['wallet_debit_type'] ?? 'NGN';
            $amountToFundWallet = $data['amount'];


            $platformBalance = app(ZiiroPayWalletService::class)->ensureSufficientBalance($amountToFundWallet);
            if ($platformBalance['balance'] < $amountToFundWallet) {
                return [
                    'success' => false,
                    'message' => $platformBalance['message'],
                    'data' => [],
                    'status_code' => 400
                ];

            }


            $creationFee = Utility::calculateVirtualPrices($amountToFundWallet, 'virtual_card_creation_fee');
            $topupFee = Utility::calculateVirtualPrices($amountToFundWallet, 'virtual_card_topup_fee');
            $totalAmountUSDWithFee = bcadd(bcadd((string) $amountToFundWallet, (string) $creationFee, 4), (string) $topupFee, 4);
            $chargesInUsd = bcadd((string) $creationFee, (string) $topupFee, 4);
            $dollarRate = Utility::getAppBuyRate();

            if (strtoupper($walletDebitType) === 'NGN') {
                // Use exact 2-decimal NGN amounts so local wallet debit === amount + charges === SafeHaven sweep
                $principalInNaira   = bcmul((string) $amountToFundWallet, (string) $dollarRate, 2);
                $chargesInNaira     = bcmul($chargesInUsd, (string) $dollarRate, 2);
                $totalAmountToDebit = bcadd($principalInNaira, $chargesInNaira, 2);
                $balanceBefore      = bcadd((string) $wallet->amount, '0', 2);
            } else {
                $principalInNaira   = '0.00';
                $chargesInNaira     = '0.00';
                $totalAmountToDebit = $totalAmountUSDWithFee;
                $balanceBefore      = (string) $usdtWallet->balance;
            }

            VirtualLogger::log("[VIRTUAL-CARD-CREATE] User {$user->id} - Wallet Type: {$walletDebitType}, Amount to Fund: {$amountToFundWallet}, Total Debit: {$totalAmountToDebit}, Balance: {$balanceBefore}", [
                ['correlation_id' => $idempotencyKey]
            ]);

            if (bccomp((string) $balanceBefore, (string) $totalAmountToDebit, strtoupper($walletDebitType) === 'NGN' ? 2 : 4) < 0) {
                VirtualLogger::log("[VIRTUAL-CARD-CREATE] Insufficient funds for user {$user->id}. Required: {$totalAmountToDebit}, Available: {$balanceBefore}", [
                    ['correlation_id' => $idempotencyKey]
                ]);
                return [
                    'success' => false,
                    'message' => 'Insufficient funds',
                    'data' => [],
                    'status_code' => 400
                ];
            }

            return match (strtoupper($walletDebitType)) {
                'NGN' => $this->processNGNDebitCardCreation($data, $user, $wallet, $balanceBefore, $totalAmountToDebit, $amountToFundWallet, $chargesInNaira, $principalInNaira),
                'USD' => $this->processUSDDebitCardCreation($data, $user, $usdtWallet, $balanceBefore, $totalAmountToDebit, $amountToFundWallet, $chargesInUsd),
                default => [
                    'success' => false,
                    'message' => 'Invalid wallet debit type',
                    'data' => [],
                    'status_code' => 400
                ]
            };

        }, 'VIRTUAL-CARD-CREATE', $idempotencyKey);
    }



    /**
     * Process NGN-funded unified card creation
     */
    private function processNGNDebitCardCreation($data, $user, $wallet, $balanceBefore, $totalAmountToDebit, $amountToCredit, $charges, ?string $principalInNaira = null): array
    {
        $liquidityBlock = $this->verifySafeHavenLiquidityForNgnCard($user, (string) $totalAmountToDebit, 'card_creation');
        if ($liquidityBlock !== null) {
            return $liquidityBlock;
        }

        $principalNgn = $principalInNaira ?? bcsub(bcadd((string) $totalAmountToDebit, '0', 2), bcadd((string) $charges, '0', 2), 2);

        DB::beginTransaction();

        try {
            # Call the unified Strowallet endpoint (passes user KYC + initial funding)
            $cardResponse = $this->createVirtualCard($user, $amountToCredit);

            if ($cardResponse['success']  === false) {
                DB::rollBack();

                return [
                    'success' => false,
                    'message' => $cardResponse['message'],
                    'data' => [],
                    'status_code' => 400
                ];
            }

            # Deduct exact 2-decimal NGN total (principal + charges)
            $wallet->decrement('amount', $totalAmountToDebit);

            # Log principal in `amount` and fee in `charges` so amount + charges === totalAmountToDebit
            $transaction = $this->logTransaction($user, $principalNgn, $data, $balanceBefore, 'NGN', $cardResponse, $charges);

            # Save both customer profile and card details from response
            $this->persistCardAndCustomerRecords($user, $cardResponse['data']);

            DB::commit();

            # Safely dispatch revenue sweep (non-blocking)
            $this->safelyDispatchRevenueSweep($totalAmountToDebit, $user, $transaction, "NGN");

            try {
                event(new \App\Events\PushNotificationEvent(
                    $user,
                    'Virtual Card Created',
                    'Your virtual dollar card has been created successfully.',
                    ['category' => 'transaction']
                ));
            } catch (\Throwable) {
            }

            $apiData = $cardResponse['data']['response'] ?? $cardResponse['data'] ?? [];

            return [
                'success'     => true,
                'message'     => 'Strowallet card created successfully',
                'data'        => [
                    'card_id'               => $apiData['card_id'] ?? null,
                ],
                'status_code' => 200
            ];

        } catch (\Exception $e) {
            DB::rollBack();

            VirtualLogger::log('Error creating NGN Strowallet card', [
                'user_id' => $user->id,
                'error'   => Utility::getExceptionDetails($e)
            ]);

            return [
                'success'     => false,
                'message'     => 'Failed to create virtual card. Please try again.',
                'data'        => [],
                'status_code' => 500
            ];
        }
    }

    /**
     * Safely dispatches the revenue sweep job without throwing exceptions.
     */
    protected function safelyDispatchRevenueSweep(string $amountToDebit, User $user, TransactionLog $transaction, string $currency): void {
        $currency = strtoupper($currency);

        try {
            switch ($currency) {
                case 'NGN':
                    ProcessSafeHavenNgnRevenueSweepJob::dispatch(
                        $amountToDebit,
                        $user,
                        $transaction
                    );
                    break;

                case 'USD':
                    ProcessStrowalletUsdRevenueSweepJob::dispatch(
                        $amountToDebit,
                        $user,
                        $transaction
                    );
                    break;

                default:
                    VirtualLogger::log("Unsupported revenue sweep currency: {$currency}", [
                        'user_id'        => $user->id,
                        'transaction_id' => $transaction->id ?? null,
                        'amount'         => $amountToDebit,
                    ]);
                    break;
            }
        } catch (\Throwable $e) {
            VirtualLogger::log("Failed to dispatch {$currency} revenue sweep job: " . $e->getMessage(), [
                'user_id'        => $user->id,
                'transaction_id' => $transaction->id ?? null,
                'amount'         => $amountToDebit,
            ]);
        }
    }

    /**
     * Call Strowallet's /bitvcard/create-nfc-card/ endpoint with Query Params
     */

    public function createVirtualCard(User $user, float $amountInUSD): array
    {
        $customerId = $user->virtual_card->customer_id ?? null;

        if (empty($customerId)) {
            return [
                'success' => false,
                'message' => 'Strowallet Customer ID is missing. Please complete card KYC verification first.',
            ];
        }

        $payload = [
            'public_key'  => trim($this->publicKey),
            'name'        => trim($user->first_name . ' ' . $user->last_name),
            'customer_id' => $customerId,
            'amount'      => (string) $amountInUSD,
        ];

        if (($mode = $this->getStrowalletMode()) !== null) {
            $payload['mode'] = $mode;
        }

        VirtualLogger::log("Strowallet Card creation request", ['payload' => $payload]);

    #  3. Dispatch POST request with JSON Payload body
        $endpoint = '/bitvcard/create-nfc-card';
        $response = $this->makeApiCall($endpoint, $payload, 'POST');

        VirtualLogger::log("Strowallet Card creation response", [
            'endpoint' => $endpoint,
            'response' => $response
        ]);

    #  4. Handle Success Response
        if (!empty($response['success']) || (isset($response['status']) && strtolower($response['status']) === 'success')) {
            return [
                'success' => true,
                'message' => $response['message'] ?? 'Virtual card creation in progress.',
                'data'    => $response['response'] ?? $response['data'] ?? $response,
            ];
        }

        $errorMessage = $response['message']
            ?? $response['data']['message']
            ?? $response['response']['message']
            ?? 'An error occurred during virtual card creation';

        return [
            'success' => false,
            'message' => $errorMessage,
            'data'    => $response
        ];
    }



    private function formatPhoneNumber($phone)
    {
        if (str_starts_with($phone, '0')) {
            return '234' . substr($phone, 1);
        }

        if (!str_starts_with($phone, '234')) {
            return '234' . $phone;
        }

        return $phone;
    }

    /**
     * Persists Customer and Virtual Card details from Strowallet's exact response structure.
     */
    private function persistCardAndCustomerRecords(User $user, array $apiData): void
    {
        # The response data is nested inside 'response' key
        $responseData = $apiData['response'] ?? [];

        if (empty($responseData)) {
            return;
        }

        # 1. Save or update customer profile record in VirtualCard table
        if (!empty($responseData['customer_id'])) {
            VirtualCard::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'first_name'       => $user->first_name,
                    'last_name'        => $user->last_name,
                    'email'            => $user->email,
                    'phone'            => $user->phone,
                    'country'          => 'NIGERIA',
                    'provider'         => 'strowallet',
                    'type'             => 'strowallet',
                    'provider_user_id' => $responseData['customer_id'],
                    'customer_id'       => $responseData['customer_id'],
                ]
            );
        }

        # 2. Save the card record in UserVirtualCard table
        if (!empty($responseData['card_id'])) {
            UserVirtualCard::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'card_id' => (string) $responseData['card_id'],
                ],
                [
//                    'card_status'      => $responseData['card_status'] ?? 'processing', # 'processing' from Strowallet
                    'card_status'      => 'active', # 'processing' from Strowallet
                    'name'             => $responseData['name_on_card'] ?? trim($user->first_name . ' ' . $user->last_name),
                    'brand'            => $responseData['card_brand'] ?? 'visa',
                    'type'             => $responseData['card_type'] ?? 'virtual',
                    'reference'        => $responseData['reference'] ?? null,
                    'customer_id'      => $responseData['customer_id'] ?? null,
                    'provider_user_id' => $responseData['card_user_id'] ?? null,
                    'api_response'     => $responseData,
                ]
            );
        }
    }

    private function processUSDDebitCardCreation($data, $user, $usdtWallet, $balanceBefore, $totalAmountToDebit, $amountToCredit, $charges): array
    {
        DB::beginTransaction();

        try {
            $cardResponse = $this->createVirtualCard($user, $amountToCredit);


            if ($cardResponse['success']  === false) {
                DB::rollBack();

                return [
                    'success' => false,
                    'message' => $cardResponse['message'],
                    'data' => [],
                    'status_code' => 400
                ];
            }

            # 1. Debit Wallet
            UsdtWallet::debit($usdtWallet->user_id, $totalAmountToDebit);
            $usdtWallet->update(['last_synced_at' => now()]);

            # 2. Log Local Transaction (principal in `amount`, fee in `charges`)
            $transaction = $this->logTransaction($user, (string) $amountToCredit, array_merge($data, [
                'currency' => 'USD',
                'wallet_type' => 'USDT'
            ]), $balanceBefore, 'USD', $cardResponse, $charges);


            # 3. Save customer profile and card details
            $this->persistCardAndCustomerRecords($user, $cardResponse['data']);

            # 4. Commit Database Transaction
            DB::commit();


            # 5. Safely dispatch USD fee-only revenue sweep (principal was already spent by Strowallet on card creation)
            $this->safelyDispatchRevenueSweep((string) $charges, $user, $transaction, 'USD');

            VirtualLogger::log('USD Card created successfully from USDT wallet', [
                'user_id'    => $user->id,
                'card_id'    => $cardResponse['data']['data']['response']['card_id'] ?? null,
                'usd_amount' => $totalAmountToDebit
            ]);

            return [
                'success'     => $cardResponse['data']['data']['success'] ?? true,
                'message'     => $cardResponse['data']['data']['message'] ?? 'Strowallet card created successfully',
                'data'        => [],
                'status_code' => 200
            ];

        } catch (\Exception $e) {
            DB::rollBack();

            VirtualLogger::log('Error creating USD Strowallet card', [
                'user_id' => $user->id,
                'error'   => Utility::getExceptionDetails($e)
            ]);

            return [
                'success'     => false,
                'message'     => 'Failed to create USD card. Please try again.',
                'data'        => [],
                'status_code' => 500
            ];
        }
    }

    public  function updateCardCustomer($data)
    {
        $user = Auth::user();
        $document = $this->getUserDocumentDetails($user);

        try {
            $payload = [
                'public_key'  => $this->publicKey,
                'customerId'  => $user->kyc->customerId,
                'firstName'   => $user->first_name,
                'lastName'    => $user->last_name,
                'idImage'     => $document['idImage'] ?? '',
                'userPhoto'   => $document['selfie_image'] ?? '',
                'phoneNumber' => $user->phone ?? '',
                'country'     => $user->country ?? '',
                'city'        => $user->city ?? '',
                'state'       => $user->state ?? '',
                'line1'       => $document['address'] ?? '',
                'houseNumber' => $document['address'] ?? '12',
            ];

            return $this->makeApiCall('/bitvcard/updateCardCustomer/', $payload, 'PUT');

        } catch (\Exception $e) {
            VirtualLogger::log('Error updating card customer', ['error' => $e->getMessage()]);
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }


    private function verifySafeHavenLiquidityForNgnCard(User $user, string $requiredNgn, string $operation): ?array
    {
        $shouldAutoSweep   = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
        $preferredProvider = Settings::get('preferred_provider');

        if ($shouldAutoSweep || $preferredProvider !== 'safehaven') {
            return null;
        }

        $virtualAccount = $user->virtual_accounts()
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first();

        if (!$virtualAccount) {
            VirtualLogger::error("[VIRTUAL-CARD-LIQUIDITY] Missing SafeHaven virtual account for user {$user->id} during {$operation}.");
            return [
                'success'     => false,
                'message'     => 'Your funding account is not yet configured. Please contact support.',
                'data'        => [],
                'status_code' => 400,
            ];
        }

        $liquidity = app(SafeHavenSettlementService::class)->verifyVirtualAccountLiquidity(
            $virtualAccount,
            bcadd($requiredNgn, '0', 2),
            'virtual_card',
            $user
        );

        if (!($liquidity['sufficient'] ?? false)) {
            VirtualLogger::log("[VIRTUAL-CARD-LIQUIDITY] Blocked {$operation} for user {$user->id}", [
                'required_ngn' => $requiredNgn,
                'reason'       => $liquidity['reason'] ?? 'unknown',
                'delta'        => $liquidity['delta'] ?? null,
            ]);

            return [
                'success'     => false,
                'message'     => $liquidity['user_message'] ?: 'Insufficient balance in your funding account.',
                'data'        => [],
                'status_code' => 400,
            ];
        }

        return null;
    }

    private function logTransaction($user, $principalAmount, $data, $amountBefore, $currency, $providerResponse, $charges)
    {
        $wallet = $user->wallet()->first();
        $amountAfter = $wallet->fresh()->amount;

        return TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'debit',
            'category' => 'virtual_card_funding',
            'amount' => $principalAmount,
            'charges' => $charges ?? '0.00',
            'amount_before' => $amountBefore,
            'amount_after' => $amountAfter,
            'transaction_reference' => Utility::txRef("virtual", "system"),
            'service_type' => 'virtual_card',
            'status' => 'successful',
            'image'  => url('/assets/images/virtual-card-icon.jpg'),
            'provider' => 'system',
            'channel' => 'Internal',
            'currency' => $currency ?? "USD",
            'description' => "Card creation & top-up",
            'payload' => $data,
            'provider_response' => ($providerResponse)
        ]);
    }


    private function getExistingStrowalletAccount($user): ?array
    {
        $existingAccount = VirtualCard::where('user_id', $user->id)
            ->where('provider', 'strowallet')
            ->where('type', 'strowallet')
            ->first();

        if (!$existingAccount) {
            return null;
        }

        return [
            'success' => true,
            'message' => 'Strowallet account already exists',
            'data' => [
                'customer' => $existingAccount,
            ]
        ];
    }



    /**
     * Save virtual user details with returned provider customer_id
     */
    protected function saveUserVirtualData(array $kycPayload, $user, string $providerCustomerId, array $apiResponse): VirtualCard
    {
    #  Extract status directly from response data
        $providerStatus = strtolower($apiResponse['data']['status'] ?? 'pending');

        $cardStatus = match ($providerStatus) {
            'approved', 'success' => 'approved',
            'pending', 'initiated' => 'pending',
            default                => 'kyc_submitted',
        };

        return VirtualCard::updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'strowallet'],
            [
                'first_name'       => $user->first_name,
                'last_name'        => $user->last_name,
                'email'            => $user->email,
                'phone'            => $user->phone,
                'country'          => 'NGA',
                'state'            => $kycPayload['state'] ?? '',
                'city'             => $kycPayload['city'] ?? '',
                'provider'         => 'strowallet',
                'type'             => 'strowallet',
                'address'          => $kycPayload['line1'] ?? '',
                'id_type'          => $kycPayload['id_type'] ?? '',
                'id_number'        => $kycPayload['id_number'] ?? '',
                'user_id'          => $user->id,
                'provider_user_id' => $providerCustomerId,
                'customer_id'      => $providerCustomerId,
                'card_status'      => $cardStatus,
                'api_response'     => ($apiResponse),
            ]
        );
    }


    private function getVirtualUserPayload($user): array
    {
        $kyc = $user->kyc;
        $document = $this->getUserDocumentDetails($user);
        return [
            'public_key'    => $this->publicKey,
            'firstName'     => $user->first_name,
            'lastName'      => $user->last_name,
            'idNumber'      => $document['idNumber'],
            'idType'        => $document['idType'],
            'customerEmail' =>  $user->email,
            'phoneNumber' => $this->formatPhoneNumber($user->phone),
            'dateOfBirth'   => $this->formatDateOfBirth($kyc->dob) ,
            'idImage'       => $document['idImage'],
            'userPhoto'     => $document['selfie_image'],
            'line1'         => $document['address'],
            'houseNumber'   => $kyc->house_number ?? '12',
            'state'         => $kyc->state ?? 'Lagos',
            'zipCode'       => $kyc->postal_code ?? '100001',
            'city'          => $kyc->city ?? 'Ikeja',
            'country'       => "NIGERIA"
        ];
    }

    public function generateRandomEmail(): string
    {
        $randomUsername = Str::lower(Str::random(10));
        return $randomUsername . '@gmail.com';
    }

    private function formatDateOfBirth($dob): ?string
    {
        if (empty($dob) || $dob === '-') {
            return null;
        }

        return Carbon::parse($dob)->format('m/d/Y');
    }

    private function getUserDocumentDetails($user): array
    {
        $type = $user->kyc->document_type;
        $documentId =  $user->kyc->document_number;

        $documentType = match ($type) {
            'national', 'National Identification Number Slip' => 'nin',
            'PASSPORT_ID' => 'Passport',
            default => 'nin',
        };

        $fallbackAddress = $this->getDynamicAddressForUser($user->id);

        $addressLine = $fallbackAddress['line1'];
        $city        =  $fallbackAddress['city'];
        $state       =  $fallbackAddress['state'];
        $postalCode  =  $fallbackAddress['postal_code'];

        return [
            'idNumber'     => $documentId,
            'idType'       => $documentType,
            'idImage' => $user->kyc->id_image_url
                ? url($user->kyc->id_image_url)
                : null,
            'dob'          => $user->kyc->dob,
            'selfie_image' => $user->kyc->selfie_image
                ? url($user->kyc->selfie_image)
                : null,
            'address'      => $addressLine,
            'line1'        => $addressLine,
            'city'         => $city,
            'state'        => $state,
            'zipCode'      => $postalCode,
            'country'      => 'NGA',


        ];
    }

    public function getVirtualCardCustomer(): array
    {
        $user = auth()->user();
        $kycCard = $user->virtual_card;

        if (!$kycCard) {
            return [
                'success' => false,
                'message' => 'No Strowallet accout found for user',
                'data' => [],
            ];
        } ;

            return [
                'success' => true,
                'message' => 'Customer details fetched successfully.',
                'data' => [
                    'customer_data' =>  $this->buildCustomerData($user, $kycCard),
                    'card_details'  => $user->virtual_cards,
                ],
            ];

    }


    private function buildCustomerData(User $user, VirtualCard $virtualCard): array
    {
        return [
            'dateOfBirth'   => $user->dob,
            'customerEmail' => $user->email,
            'firstName'     => $user->first_name,
            'lastName'      => $user->last_name,
            'line1'         => $user->address,
            'status'        => $user->kyc_level,
            'idImage'       => $user->id_image,
            'userPhoto'     => $user->selfie_image,
            'customerId'    => $virtualCard->customer_id,
        ];
    }

    public function getCardDetails($cardId): array
    {
        $publicKey = trim($this->publicKey ?? '');

        // 1. Build Query Parameters
        $queryParams = [
            'public_key' => $publicKey,
            'card_id'    => $cardId,
        ];

        if (($mode = $this->getStrowalletMode()) !== null) {
            $queryParams['mode'] = $mode;
        }

        $endpoint = '/bitvcard/fetch-nfccard-detail/?' . http_build_query($queryParams);

        // 2. Build Payload Body (In case makeApiCall sends GET body or headers)
        $payload = [
            'public_key' => $publicKey,
            'card_id'    => $cardId,
        ];
        if (isset($queryParams['mode'])) {
            $payload['mode'] = $queryParams['mode'];
        }

        // 3. Make GET Request
        $response = $this->makeApiCall($endpoint, $payload, 'GET');

        // REMOVED: echo json_encode($responseData); (This was causing corrupted double JSON responses)

        $responseData = $response['data']['response']['card_detail']
            ?? $response['data']['card_detail']
            ?? $response['data']
            ?? [];

        // 4. Check Root-Level Failure
        if (($response['success'] ?? false) === false) {
            return [
                'success' => false,
                'message' => $response['message'] ?? $response['data']['message'] ?? 'The public key field is required.',
                'data'    => [],
            ];
        }

        // 5. Check Provider Inner Success Flag
        $providerSuccess = $response['data']['success'] ?? true;
        $providerMessage = $response['data']['message'] ?? $response['message'] ?? 'Card details retrieved successfully.';

        if ($providerSuccess === false || $providerSuccess === 'false') {
            return [
                'success' => false,
                'message' => $providerMessage,
                'data'    => [],
            ];
        }

        return [
            'success' => true,
            'message' => $providerMessage,
            'data'    => $responseData,
        ];
    }
    public function getCardTransactions($cardId): array
    {
        $publicKey = trim($this->publicKey );

                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 // 1. Build Query Parameters according to OpenAPI spec
        $queryParams = [
            'public_key' => $publicKey,
            'card_id'    => $cardId,
        ];

        if (($mode = $this->getStrowalletMode()) !== null) {
            $queryParams['mode'] = $mode;
        }

        // 2. Build endpoint without trailing slash before question mark
        $endpoint = '/bitvcard/nfc-card-transactions?' . http_build_query($queryParams);

        // 3. Make GET Request
        $response = $this->makeApiCall($endpoint, [], 'GET');

        // 4. Extract card_transactions matching OpenAPI structure: response.card_transactions
        $transactions = $response['data']['response']['card_transactions']
            ?? $response['response']['card_transactions']
            ?? $response['data']['card_transactions']
            ?? [];

        // 5. Check Root-Level / Network Failure
        if (($response['success'] ?? false) === false) {
            return [
                'success' => false,
                'message' => $response['message'] ?? $response['data']['message'] ?? 'Failed to fetch card transactions.',
                'data'    => [],
            ];
        }

        // 6. Check Provider Inner Success Flag
        $providerSuccess = $response['data']['success'] ?? $response['success'] ?? true;
        $providerMessage = $response['data']['message'] ?? $response['message'] ?? 'Card transactions retrieved successfully.';

        if ($providerSuccess === false || $providerSuccess === 'false') {
            return [
                'success' => false,
                'message' => $providerMessage,
                'data'    => [],
            ];
        }

        return [
            'success' => true,
            'message' => $providerMessage,
            'data'    => $transactions,
        ];
    }
    public function processCardFunding(array $validated): array
    {
        try {
            $user = Auth::user();
            $virtualCard = UserVirtualCard::where('card_id', $validated['card_id'])
                ->where('user_id', $user->id)
                ->first();

            if (!$virtualCard) {
                return [
                    'success' => false,
                    'message' => 'Virtual card not found or does not belong to you',
                    'data' => [],
                    'status_code' => 404
                ];
            }

            if (!$this->verifyTransactionPin($user, $validated['transaction_pin'])) {
                return [
                    'success' => false,
                    'message' => 'Invalid transaction PIN',
                    'data' => [],
                    'status_code' => 200
                ];
            }
            $fundingType = ($validated['funding_type'] ?? 'NGN');
            $amountInUSD =  $validated['amount'];

            /**
             *  Minimum $3 Funding Check
             * - If NGN, convert to USD first.
             * - If USD, check directly.
             */
            if ($amountInUSD < 3) {
                return [
                    'success' => false,
                    'message' => 'Minimum funding amount is $3 or equivalent in NGN.',
                    'data' => [],
                    'status_code' => 200
                ];
            }

            $platformBalance = app(ZiiroPayWalletService::class)->ensureSufficientBalance($amountInUSD);
            if($amountInUSD > $platformBalance['balance']){
                return [
                    'success' => false,
                    'message' => $platformBalance['message'],
                    'data' => [],
                    'status_code' => 400
                ];

            }

            $topupFeeUSD  = Utility::calculateVirtualPrices($amountInUSD, 'virtual_card_topup_fee');
            $idempotencyKey = request()->attributes->get('idempotency_key');

            if ($fundingType === 'NGN') {
                return $this->processNGNCardFunding($validated, $user, $virtualCard, $amountInUSD, $topupFeeUSD, $idempotencyKey);
            } elseif ($fundingType === 'USD') {
                return $this->processUSDCardFunding($validated, $user, $virtualCard, $amountInUSD, $topupFeeUSD, $idempotencyKey);
            } else {
                return [
                    'success' => false,
                    'message' => 'Invalid funding type. Use NGN or USD',
                    'data' => [],
                    'status_code' => 400
                ];
            }

        } catch (\Exception $e) {
            VirtualLogger::error('Error funding card', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'validated' => $validated
            ]);

            return [
                'success' => false,
                'message' => 'An unexpected error occurred while funding your card',
                'data' => [],
                'status_code' => 500
            ];
        }
    }



    private function processNGNCardFunding(array $validated, $user, $virtualCard, float $amountInUSD, float $topupFeeUSD, $idempotencyKey = null): array
    {
        $wallet = Wallet::where('user_id', $user->id)->first();
        if (!$wallet) {
            return ['success' => false, 'message' => 'Wallet not found', 'data' => [], 'status_code' => 404];
        }

        $conversionRate      = Utility::getAppBuyRate();
        $amountInNGN         = bcmul((string) $amountInUSD, (string) $conversionRate, 2);
        $topupFeeNGN         = bcmul((string) $topupFeeUSD, (string) $conversionRate, 2);
        $totalAmountToDeduct = bcadd($amountInNGN, $topupFeeNGN, 2);

        $liquidityBlock = $this->verifySafeHavenLiquidityForNgnCard($user, $totalAmountToDeduct, 'card_funding');
        if ($liquidityBlock !== null) {
            return $liquidityBlock;
        }

        $queryParams = $this->getFundingPayload($validated);
        $endpoint    = '/bitvcard/fund-withdraw-nfccard/?' . http_build_query($queryParams);

        $localReference = $idempotencyKey ? 'NGN_FUND_' . $idempotencyKey : 'NGN_FUND_' . (string) Str::uuid();

        # STEP 1: short transaction. Lock wallet, check balance, debit, create "processing" log
        $failure = null;

        try {
            $transaction = DB::transaction(function () use (
                $wallet, $user, $totalAmountToDeduct, $amountInNGN, $topupFeeNGN, $amountInUSD,
                $localReference, $validated, &$failure
            ) {
                $locked = Wallet::whereKey($wallet->id)->lockForUpdate()->first();
                $balanceBefore = (string) $locked->amount;

                if (bccomp($balanceBefore, $totalAmountToDeduct, 2) < 0) {
                    $failure = 'Insufficient wallet balance';
                    return null;
                }

                $newBalance = Wallet::remove_From_wallet($totalAmountToDeduct);

                return TransactionLog::create([
                    'user_id' => $user->id,
                    'wallet_id' => $wallet->id,
                    'type' => 'debit',
                    'category' => 'virtual_card_funding',
                    'amount' => $amountInNGN,
                    'charges' => $topupFeeNGN,
                    'transaction_reference' => $localReference,
                    'service_type' => 'virtual_card',
                    'amount_before' => $balanceBefore,
                    'amount_after' => $newBalance,
                    'status' => 'processing',
                    'provider' => 'strowallet',
                    'image' => url('/assets/images/virtual-card-icon.jpg'),
                    'channel' => 'api',
                    'currency' => 'NGN',
                    'description' => "Funded virtual card with \${$amountInUSD}. Total: ₦" . number_format((float) $totalAmountToDeduct, 2)
                        . " (₦" . number_format((float) $amountInNGN, 2) . " + ₦" . number_format((float) $topupFeeNGN, 2) . " fee)",
                    'payload' => $validated,
                ]);
            });
        } catch (\Throwable $e) {
            VirtualLogger::log('NGN funding: failed before provider call', ['error' => $e->getMessage(), 'user_id' => $user->id]);
            return ['success' => false, 'message' => 'Unable to start card funding', 'data' => [], 'status_code' => 500];
        }

        if (!$transaction) {
            return ['success' => false, 'message' => $failure ?? 'Unable to start card funding', 'data' => [], 'status_code' => 400];
        }

        # STEP 2: provider call, OUTSIDE any transaction
        try {
            $response = $this->makeApiCall($endpoint, [], 'POST', false);
//           $response =  $this->getMockedCardFundingResponse();
        } catch (\Throwable $e) {
            # Unknown outcome. Do NOT refund.
            VirtualLogger::log('NGN funding: provider call threw, leaving processing', [
                'reference' => $localReference, 'error' => $e->getMessage(),
            ]);
            return $this->pendingResponse($localReference);
        }

        VirtualLogger::log('NGN Card funding response: ' . json_encode($response));

        $statusCode = $response['status_code'] ?? null;
        $wrappedFailure = ($response['success'] ?? false) === true
            && isset($response['data']['success'])
            && $response['data']['success'] === false;
        $httpClientError = ($response['success'] ?? false) !== true
            && $statusCode !== null && $statusCode >= 400 && $statusCode < 500;

        # STEP 3a: explicit failure, so refund and mark failed
        if ($wrappedFailure || $httpClientError) {
            $this->refundFailedNgnFunding($transaction, $wallet, $totalAmountToDeduct, $response);

            return [
                'success' => false,
                'message' => $response['data']['message'] ?? $response['message'] ?? 'Card funding failed',
                'data' => $response['data'] ?? [],
                'status_code' => $statusCode ?? 400,
            ];
        }

        # STEP 3b: ambiguous (5xx, malformed, no status). Leave processing and reconcile later
        if (($response['success'] ?? false) !== true) {
            $transaction->update(['provider_response' => $response]);
            return $this->pendingResponse($localReference);
        }

        # STEP 3c: provider accepted
        $apiData    = $response['data']['response'] ?? $response['data'] ?? [];
        $apiMessage = $response['data']['message'] ?? 'Card funding processed';
        $apiStatus  = $apiData['status'] ?? 'pending';
        $reference  = $apiData['reference'] ?? $localReference;

        $transaction->update([
//            'status' => $apiStatus,
            'status' => 'success',
            'transaction_reference' => $reference,
            'provider_response' => $response,
        ]);

        # Check what this should receive. USD version passes the fee only
        $this->safelyDispatchRevenueSweep($totalAmountToDeduct, $user, $transaction, 'NGN');

        return [
            'success' => true,
            'message' => $apiMessage,
            'data' => [
                'status' => $apiStatus,
                'card_id' => $apiData['card_id'] ?? $apiData['cardId'] ?? $validated['card_id'],
                'amount_funded_usd' => $amountInUSD,
                'amount_charged_ngn' => $amountInNGN,
                'topup_fee_ngn' => $topupFeeNGN,
                'total_deducted_ngn' => $totalAmountToDeduct,
                'new_balance' => $transaction->amount_after,
                'currency' => 'NGN',
                'narrative' => $apiData['narrative'] ?? null,
                'reference' => $reference,
            ],
            'provider_response' => $response,
            'status_code' => 200,
        ];
    }

    private function refundFailedNgnFunding(TransactionLog $transaction, $wallet, string $total, array $response): void
    {
        DB::transaction(function () use ($transaction, $wallet, $total, $response) {
            $log = TransactionLog::whereKey($transaction->id)->lockForUpdate()->first();

            if (!$log || $log->status !== 'processing') {   # prevents double refund
                return;
            }

            $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->first();
            if ($lockedWallet) {
                $lockedWallet->amount = bcadd((string) $lockedWallet->amount, bcadd($total, '0', 2), 2);
                $lockedWallet->save();
            }

            $log->update([
                'status' => 'failed',
                'fee_sweep_status' => $log->fee_sweep_status ?? 'skipped_failed',
                'provider_response' => $response,
            ]);
        });
    }

    private function processUSDCardFunding(array $validated, $user, $virtualCard, $amountInUSD, $topupFeeUSD, $idempotencyKey = null): array
    {
        $usdtWallet = $user->usdtWallet()->first();

        if (!$usdtWallet) {
            return ['success' => false, 'message' => 'USDT Wallet not found', 'data' => [], 'status_code' => 404];
        }

        $totalAmountToDeduct = bcadd((string) $amountInUSD, (string) $topupFeeUSD, 8);
        $queryParams = $this->getFundingPayload($validated);
        $endpoint    = '/bitvcard/fund-withdraw-nfccard/?' . http_build_query($queryParams);

        # Our own reference, created BEFORE the provider call
        $localReference = $idempotencyKey ? 'USD_FUND_' . $idempotencyKey : 'USD_FUND_' . (string) Str::uuid();

        # STEP 1: short transaction, debit + "processing" log, then commit
        try {
            $transaction = DB::transaction(function () use ($usdtWallet, $user, $totalAmountToDeduct, $amountInUSD, $topupFeeUSD, $localReference, $validated, &$debitResult) {
                $debitResult = UsdtWallet::debit($usdtWallet->user_id, $totalAmountToDeduct, throwOnFailure: false);

                if (!$debitResult['success']) {
                    return null;
                }

                return TransactionLog::create([
                    'user_id' => $user->id,
                    'wallet_id' => null,
                    'type' => 'debit',
                    'category' => 'virtual_card_funding',
                    'amount' => $amountInUSD,
                    'charges' => $topupFeeUSD,
                    'transaction_reference' => $localReference,
                    'service_type' => 'virtual_card',
                    'amount_before' => $debitResult['before'],
                    'amount_after' => $debitResult['after'],
                    'status' => 'processing',
                    'image' => url('/assets/images/virtual-card-icon.jpg'),
                    'provider' => 'strowallet',
                    'channel' => 'api',
                    'currency' => 'USD',
                    'description' => "Funded virtual card with \${$amountInUSD} + \${$topupFeeUSD} fee from USDT wallet",
                    'payload' => $validated,
                ]);
            });
        } catch (\Throwable $e) {
            VirtualLogger::log('USD funding: failed before provider call', ['error' => $e->getMessage(), 'user_id' => $user->id]);
            return ['success' => false, 'message' => 'Unable to start card funding', 'data' => [], 'status_code' => 500];
        }

        if (!$transaction) {
            return [
                'success' => false,
                'message' => $debitResult['message'] ?? 'Insufficient wallet balance',
                'data' => [],
                'status_code' => 400,
            ];
        }

        # STEP 2: provider call, OUTSIDE any transaction
        try {
            $response = $this->makeApiCall($endpoint, [], 'POST', false);
//            $response =  $this->getMockedCardFundingResponse();
        } catch (\Throwable $e) {
            # Unknown outcome (timeout etc.). Do NOT refund. Money may have moved.
            VirtualLogger::log('USD funding: provider call threw, leaving processing', [
                'reference' => $localReference, 'error' => $e->getMessage(),
            ]);
            return $this->pendingResponse($localReference);
        }

        VirtualLogger::log('USD Card funding response: ' . json_encode($response));

        $statusCode = $response['status_code'] ?? null;
        $wrappedFailure = ($response['success'] ?? false) === true
            && isset($response['data']['success'])
            && $response['data']['success'] === false;
        $httpClientError = ($response['success'] ?? false) !== true
            && $statusCode !== null && $statusCode >= 400 && $statusCode < 500;

        # STEP 3a: EXPLICIT failure, so refund and mark failed
        if ($wrappedFailure || $httpClientError) {
            $this->refundFailedFunding($transaction, $user, $totalAmountToDeduct, $response);

            return [
                'success' => false,
                'message' => $response['data']['message'] ?? $response['message'] ?? 'Card funding failed',
                'data' => $response['data'] ?? [],
                'status_code' => $statusCode ?? 400,
            ];
        }

        # STEP 3b: ambiguous (5xx, no status, malformed). Leave processing, reconcile later
        if (($response['success'] ?? false) !== true) {
            $transaction->update(['provider_response' => $response]);
            return $this->pendingResponse($localReference);
        }

        # STEP 3c: provider accepted
        $apiData    = $response['data']['response'] ?? $response['data'] ?? [];
        $apiMessage = $response['data']['message'] ?? 'Card funding processed';
        $apiStatus  = $apiData['status'] ?? 'pending';
        $reference  = $apiData['reference'] ?? $localReference;

        $transaction->update([
//            'status' => $apiStatus,
            'status' => 'success',
            'transaction_reference' => $reference,   # provider ref, so webhooks can match
            'provider_response' => $response,
        ]);

        $this->safelyDispatchRevenueSweep((string) $topupFeeUSD, $user, $transaction, 'USD');

        return [
            'success' => true,
            'message' => $apiMessage,
            'data' => [
                'status' => $apiStatus,
                'card_id' => $apiData['card_id'] ?? $apiData['cardId'] ?? $validated['card_id'],
                'amount_funded_usd' => $amountInUSD,
                'topup_fee_usd' => $topupFeeUSD,
                'total_deducted_usd' => $totalAmountToDeduct,
                'new_balance' => $transaction->amount_after,
                'currency' => 'USD',
                'narrative' => $apiData['narrative'] ?? null,
                'reference' => $reference,
            ],
            'provider_response' => $response,
            'status_code' => 200,
        ];
    }

    private function pendingResponse(string $reference): array
    {
        return [
            'success' => true,
            'message' => 'Your card funding is being processed. You will be notified once it completes.',
            'data' => ['status' => 'processing', 'reference' => $reference],
            'status_code' => 202,
        ];
    }

    private function refundFailedFunding(TransactionLog $transaction, $user, string $total, array $response): void
    {
        DB::transaction(function () use ($transaction, $user, $total, $response) {
            $log = TransactionLog::whereKey($transaction->id)->lockForUpdate()->first();

            # Guard against double refund
            if ($log->status !== 'processing') {
                return;
            }

            UsdtWallet::credit($user->id, $total);   // use your actual credit/refund method
            $log->update(['status' => 'failed', 'provider_response' => $response]);
        });
    }

    private function getFundingPayload($data): array
    {
        return  [
            'card_id'    => $data['card_id'],
            'amount'     => $data['amount'],
            'type'       => "fund",
            'public_key' => $this->publicKey,
        ];
    }


    public function makeApiCall(string $endpoint, array $data = [], string $method = 'POST', bool $asForm = true): array
    {
        try {
            # Prevent redirect method downgrades (301/302 redirects converting POST to GET)
            $http = Http::acceptJson()->withOptions([
                'allow_redirects' => [
                    'strict' => true, # Preserves POST method upon redirects
                ],
            ]);

            $url = $this->baseUrl . $endpoint;
            $method = strtoupper($method);

            # Only apply form-encoding to state-changing methods (POST, PUT, PATCH)
            if ($asForm && $method !== 'GET') {
                $http->asForm();
            }

            # Handle GET requests cleanly
            if ($method === 'GET') {
                // Extract query parameters if they were hardcoded into $endpoint string
                $parsedUrl = parse_url($url);
                $existingQuery = [];

                if (isset($parsedUrl['query'])) {
                    parse_str($parsedUrl['query'], $existingQuery);
                }

                // Merge endpoint string params with $data array
                $finalQueryParams = array_merge($existingQuery, $data);
                $cleanUrl = strtok($url, '?');

                $response = $http->get($cleanUrl, $finalQueryParams);
            } else {
                $response = match ($method) {
                    'POST'  => empty($data) ? $http->withBody('', 'application/x-www-form-urlencoded')->post($url) : $http->post($url, $data),
                    'PATCH' => $http->patch($url, $data),
                    'PUT'   => $http->put($url, $data),
                    default => throw new \Exception("Unsupported HTTP method: {$method}")
                };
            }

            $responseData = $response->json() ?? [];

            if ($response->successful()) {
                return [
                    'success'     => true,
                    'data'        => $responseData,
                    'status_code' => $response->status()
                ];
            }

            # 1. Extract raw error string to catch provider balance/fund keywords
            $rawResponseBody = mb_strtolower($response->body());

            # 2. Extract detailed error message from response array structure
            $errorMessage = $responseData['message']
                ?? $responseData['error']
                ?? $responseData['response']['message']
                ?? 'Unable to process request, try again later';

            # 3. Handle Provider Balance / Insufficient Settlement Errors globally
            if (
                str_contains($rawResponseBody, 'insufficient balance') ||
                str_contains($rawResponseBody, 'insufficient funds') ||
                str_contains($rawResponseBody, 'low balance')
            ) {
                $errorMessage = 'Card creation failed due to insufficient provider settlement balance.';
            }

            return [
                'success'     => false,
                'message'     => $errorMessage,
                'errors'      => $responseData['errors'] ?? null,
                'data'        => $responseData,
                'status_code' => $response->status()
            ];
        } catch (\Exception $e) {
            VirtualLogger::log('Strowallet API call failed: ' . $e->getMessage());

            return [
                'success'     => false,
                'message'     => 'Unable to reach provider, please try again later',
                'status_code' => 500
            ];
        }
    }


    public function processCardWithdrawal(array $validated): array
    {
        try {
                $user = Auth::user();

                $virtualCard = UserVirtualCard::where('card_id', $validated['card_id'])
                    ->where('user_id', $user->id)
                    ->first();

                if (!$virtualCard) {
                    return [
                        'success' => false,
                        'message' => 'Virtual card not found or does not belong to you',
                        'data'    => [],
                    ];
                }

                if (!$this->verifyTransactionPin($user, $validated['transaction_pin'])) {
                    return [
                        'success'     => false,
                        'message'     => 'Invalid transaction PIN',
                        'data'        => [],
                        'status_code' => 422,
                    ];
                }

                $amountInUSD = $validated['amount'];
                $withdrawalFeeUSD = Utility::calculateVirtualPrices($validated['amount'], 'withdrawal_fee');
                $withdrawalType = $validated['withdrawal_type'] ?? 'NGN';


                if ($withdrawalType === 'NGN') {
                    return $this->processNGNWithdrawal($validated, $user, $virtualCard, $amountInUSD, $withdrawalFeeUSD);
                }

                if ($withdrawalType === 'USD') {
                    return $this->processUSDWithdrawal($validated, $user, $virtualCard, $amountInUSD, $withdrawalFeeUSD);
                }
                return [
                    'success'     => false,
                    'message'     => 'Invalid withdrawal type. Use NGN or USD',
                    'data'        => [],
                    'status_code' => 400,
                ];
        } catch (\Throwable $e) {
            VirtualLogger::log('Error processing card withdrawal: ' . $e->getMessage(), [
                'line'      => $e->getLine(),
                'file'      => $e->getFile(),
                'validated' => $validated,
            ]);

            return [
                'success'     => false,
                'message'     => 'An unexpected error occurred while processing withdrawal',
                'data'        => [],
                'status_code' => 500,
            ];
        }
    }


    /**
     * Process NGN withdrawal - Credits user's NGN wallet via webhook upon completion
     */
    private function processNGNWithdrawal(array $validated, $user, $virtualCard, $amountInUSD, $withdrawalFeeUSD): array
    {
        $wallet = Wallet::where('user_id', $user->id)->first();

        if (!$wallet) {
            return [
                'success' => false,
                'message' => 'NGN Wallet not found',
                'data' => [],
                'status_code' => 404
            ];
        }

        # Precision math calculations using BCMath
        $conversionRate = (string) Utility::getAppSellRate();
        $amountInNGNStr = (string) $amountInUSD;
        $withdrawalFeeUSDStr = (string) $withdrawalFeeUSD;

        $amountInNGN = bcmul($amountInNGNStr, $conversionRate, 2);
        $withdrawalFeeNGN = bcmul($withdrawalFeeUSDStr, $conversionRate, 2);
        $netAmountToCredit = bcsub($amountInNGN, $withdrawalFeeNGN, 2);
        $walletBalance = (string) $wallet->amount;

        # Strowallet expects 'WIT' for withdrawals (matching 'FUN' for funding)
        $payload = [
            'public_key' => trim($this->publicKey),
            'card_id'    => $virtualCard->card_id ?? $validated['card_id'],
            'amount'     => $amountInUSD,
            'type'       => 'withdraw',
        ];

        VirtualLogger::log('NGN withdrawal payload:', $payload);

        $endpoint = '/bitvcard/fund-withdraw-nfccard/?' . http_build_query($payload);
        $response = $this->makeApiCall($endpoint, [], 'POST', false);

//        $response = $this->mockWithdrawalResponse();

        VirtualLogger::log("NGN Card withdrawal response: " . json_encode($response));

        if (empty($response['success'])) {
            return [
                'success' => false,
                'message' => $response['message'] ?? 'Card withdrawal failed',
                'data' => ['api_response' => $response['data'] ?? []],
                'status_code' => $response['status_code'] ?? 400,
            ];
        }

        $apiData = $response['data']['response'] ?? $response['data'] ?? [];
        $reference = $apiData['reference'] ?? null;

        if (!$reference) {
            return [
                'success' => false,
                'message' => 'Provider did not return a valid transaction reference',
                'data' => [],
                'status_code' => 502
            ];
        }

        DB::transaction(function () use ($user, $wallet, $amountInNGN, $withdrawalFeeNGN, $reference, $response, $validated, $netAmountToCredit, $conversionRate, $walletBalance, $amountInUSD) {
            TransactionLog::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'credit',
                'category' => 'virtual_card_withdrawal',
                'amount' => $amountInNGN,
                'charges' => $withdrawalFeeNGN,
                'transaction_reference' => $reference,
                'service_type' => 'virtual_card',
                'amount_before' => $walletBalance,
                'amount_after' => $walletBalance, # Webhook updates this on completion
                'status' => 'pending',
                'image'  => url('/assets/images/virtual-card-icon.jpg'),
                'provider' => 'strowallet',
                'channel' => 'api',
                'currency' => 'NGN',
                'description' => "Withdrawal of \${$amountInUSD} from virtual card. Fee: ₦" . number_format((float)$withdrawalFeeNGN, 2),
                'provider_response' => $response,
                'payload' => $validated,

            ]);
        });

        return [
            'success' => true,
            'message' => 'Withdrawal initiated successfully',
            'data' => [
                'withdrawal_status' => 'pending',
                'transaction_ref' => $reference,
                'amount_usd' => $amountInUSD,
                'amount_ngn' => $amountInNGN,
                'withdrawal_fee_ngn' => $withdrawalFeeNGN,
                'net_amount_ngn' => $netAmountToCredit,
                'conversion_rate' => $conversionRate,
            ],
            'status_code' => 200,
        ];
    }


    /**
     * Process USD withdrawal - Credits user's USDT wallet via webhook upon completion
     * @throws \Throwable
     */

    private function processUSDWithdrawal(array $validated, $user, $virtualCard,  $amountInUSD,  $withdrawalFeeUSD): array
    {
        $usdtWallet = $user->usdtWallet()->first();

        if (!$usdtWallet) {
            return [
                'success' => false,
                'message' => 'USDT Wallet not found',
                'data' => [],
                'status_code' => 404
            ];
        }

        # Precision math calculations using BCMath
        $amountInUSDStr = (string) $amountInUSD;
        $withdrawalFeeUSDStr = (string) $withdrawalFeeUSD;

        $netAmountToCredit = bcsub($amountInUSDStr, $withdrawalFeeUSDStr, 8);
        $walletBalance = (string) ($usdtWallet->balance);

        # Fixed: 'type' MUST be 'withdraw' and 'amount' cast to string
        $payload = [
            'public_key' => $this->publicKey,
            'card_id' => $validated['card_id'],
            'amount' => (string)$validated['amount'],
            'type' => 'withdraw',
        ];

        if (($mode = $this->getStrowalletMode()) !== null) {
            $payload['mode'] = $mode;
        }

        # Fixed: Added missing '?' before query string parameters
        $endpoint = '/bitvcard/fund-withdraw-nfccard/?' . http_build_query($payload);

//        $response = $this->mockWithdrawalResponse();

        $response = $this->makeApiCall($endpoint, [], 'POST');

        VirtualLogger::log("USD Card withdrawal response: ",  [$response]);

        if (empty($response['success'])) {
            return [
                'success' => false,
                'message' => $response['message'] ?? 'Card withdrawal failed',
                'data' => ['api_response' => $response['data'] ?? []],
                'status_code' => $response['status_code'] ?? 400,
            ];
        }

        $apiData = $response['data']['response'] ?? [];
        $reference = $apiData['reference'] ?? null;

        if (!$reference) {
            return [
                'success' => false,
                'message' => 'Provider did not return a valid transaction reference',
                'data' => [],
                'status_code' => 502
            ];
        }

        # Log pending transaction inside atomic block
        DB::transaction(function () use ($user, $usdtWallet, $amountInUSDStr, $withdrawalFeeUSDStr, $reference, $response, $validated, $netAmountToCredit, $walletBalance) {
            TransactionLog::create([
                'user_id' => $user->id,
                'wallet_id' => null,
                'type' => 'credit',
                'category' => 'virtual_card_withdrawal',
                'amount' => $amountInUSDStr,
                'charges' => $withdrawalFeeUSDStr,
                'transaction_reference' => $reference,
                'service_type' => 'virtual_card',
                'amount_before' => $walletBalance,
                'amount_after' => $walletBalance, # Updated on webhook
                'status' => 'pending',
                'provider' => 'strowallet',
                'channel' => 'api',
                'image'  => url('/assets/images/virtual-card-icon.jpg'),
                'currency' => 'USD',
                'description' => "Withdrawal of \${$amountInUSDStr} from virtual card. Fee: \${$withdrawalFeeUSDStr}",
                'provider_response' => ($response),
                'payload' => $validated,
            ]);
        });

        return [
            'success' => true,
            'message' => 'Withdrawal initiated successfully',
            'data' => [
                'withdrawal_status' => 'pending',
                'transaction_ref' => $reference,
                'amount_usd' => $amountInUSDStr,
                'withdrawal_fee_usd' => $withdrawalFeeUSDStr,
                'net_amount_usd' => $netAmountToCredit,
            ],
            'status_code' => 200,
        ];
    }


    /**
     * Check withdrawal status from Strowallet
     */
    public function checkWithdrawalStatus(string $reference): array
    {
        try {
            $payload = [
                'public_key' => $this->publicKey,
                'reference' => $reference,
            ];

            if (($mode = $this->getStrowalletMode()) !== null) {
                $payload['mode'] = $mode;
            }

            $endpoint = '/bitvcard/fund-withdraw-nfccard/?' . http_build_query($payload);
            $response = $this->makeApiCall($endpoint, [], 'POST');


            $queryString = http_build_query($payload);
            $endpoint = '/bitvcard/getcard_withdrawstatus/?' . $queryString;

            return $this->makeApiCall($endpoint, [], 'GET');

        } catch (\Exception $e) {
            VirtualLogger::error('Error checking withdrawal status', [
                'reference' => $reference,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'Failed to check withdrawal status'
            ];
        }
    }



    public function processCardUnFreezing(array $validated): array
    {
        // Map internal action ('freeze'/'unfreeze') or direct status to Ziiropay's required values ('frozen'/'active')
        $rawStatus = strtolower(trim($validated['status'] ?? $validated['action'] ?? 'frozen'));
        $status = match ($rawStatus) {
            'freeze', 'frozen'     => 'frozen',
            'unfreeze', 'active'   => 'active',
            default                => throw new \InvalidArgumentException("Invalid card status: {$rawStatus}"),
        };

        $queryParams = http_build_query([
            'public_key' => $this->publicKey,
            'card_id'    => $validated['card_id'],
            'status'     => $status,
            'mode'       => $this->mode ?? 'sandbox',
        ]);

        $endpoint = '/bitvcard/nfc-cards/status?' . $queryParams;

        $response = $this->makeApiCall($endpoint, [], 'POST');

        $providerSuccess = ($response['success'] ?? false) === true;
        $providerMessage = data_get($response, 'data.message')
            ?? ($response['message'] ?? 'Unknown provider response');

        if (!$providerSuccess) {
            return [
                'success'     => false,
                'message'     => $providerMessage,
                'status_code' => $response['status_code'] ?? 422,
            ];
        }

        // Wrap only local database updates in a transaction
        DB::transaction(function () use ($validated, $status) {
            // Update local card record status here if applicable
            UserVirtualCard::where('card_id', $validated['card_id'])->update(['status' => $status, 'card_status' => $status]);
        });

        return [
            'success'     => true,
            'message'     => $providerMessage,
            'status_code' => 200,
        ];
    }


    public function getStrowalletMode(): ?string
    {
        return config('services.strollwallet.mode') === 'sandbox' ? 'sandbox' : null;
    }
    /**
     * Verify user's transaction PIN
     */
    private function verifyTransactionPin($user, string $pin): bool
    {
        return password_verify($pin, $user->pin);
    }



}
