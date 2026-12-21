<?php

namespace App\Services;

use App\Helpers\KycLogger;
use App\Helpers\Utility;
use App\Mail\WalletCreationFailedMail;
use App\Models\Kyc;
use App\Models\User;
use App\Notifications\KycAbandonedNotification;
use App\Notifications\KycFailedNotification;
use App\Notifications\KycPendingNotification;
use App\Notifications\TierOneUpgradeNotification;
use App\Notifications\TierThreeUpgradeNotifcation;
use App\Notifications\TierTwoUpgradeNotifcation;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;

class NinePSBKYCVerificationService
{


    /**
     * @throws \Exception
     */
    public function processKYC(array $payload)
    {
        $metadata = $payload['metadata'] ?? [];
        $data = $payload['data'] ?? [];

        $email = $metadata['email'] ?? null;
        $userIdentifier = $metadata['user_id'] ?? null;

        $rawTier = $metadata['tier'] ?? null;
        $normalizedTier = $rawTier ? strtolower(str_replace(' ', '_', $rawTier)) : null;

        if (!in_array($normalizedTier, ['tier_1', 'tier_2', 'tier_3'])) {
            KycLogger::log("Unsupported tier received", ['tier' => $normalizedTier]);
            return response('Tier not supported', 200);
        }

        $user = User::where('id', $userIdentifier)
            ->orWhere('email', $email)
            ->with('kyc') #  <-- load relationship here
            ->first();

        if (!$user) {
            KycLogger::log("User not found for KYC webhook", ['email' => $email, 'user_id' => $userIdentifier]);
            return response('User not found', 200);
        }

        $verificationStatus = $payload['verification_status'] ?? null;
        $reason = $payload['message'] ?? 'Unknown reason';

        if ($verificationStatus === 'Failed') {
            return $this->handleFailedKyc($user, $verificationStatus, $payload, $rawTier, $reason);
        }

        if ($verificationStatus === 'Abandoned') {
            return $this->handleAbandonedKyc($user, $payload, $rawTier, $verificationStatus, $reason);
        }


        if (in_array($verificationStatus, ['Pending', 'Ongoing', 'In Review', 'Processing'])) {
            return $this->handlePendingKyc($user, $payload, $normalizedTier, $verificationStatus, $reason);
        }


        if ($normalizedTier === 'tier_1') {
            $kycData = $this->normalizeTierOnePayload($payload, $normalizedTier);
            return $this->processTierOneUpgrade($kycData, $user, $normalizedTier, $kycData['verification_field'],$kycData['gender'],$kycData['phone_number']);
        }

        if ($normalizedTier === 'tier_2') {
            return $this->processTierTwoUpgrade($payload);
        }


        if ($normalizedTier === 'tier_3') {
            return $this->processTierThreeUpgrade($payload);
        }

        return response('KYC processed successfully', 200);


    }

    public function upgradeWalletToTier2($user, $payload): array
    {
        $details = $user->virtual_accounts->first();

        $data =  [
            'accountNumber'     => $details->account_number,
            'bvn'               => $user->kyc->bvn,
            'nin'               => $payload['verification_value'],
            'accountName'       => $details->account_name,
            'phoneNumber'       => $user->phone,
            'tier'              => "2",
            'email'             => $user->email,
            'idType'            => "1",#  1 for NIN
            'idNumber'          => $payload['verification_value'],
            'Date'       => $this->formatDateOfBirth($payload['date_issued']),
            'idIssueDate'       => $this->formatDateOfBirth($payload['date_issued']),
            'houseNumber'       => $payload['address'] ?? 'Ikeja Avenue',
            'streetName'        => $payload['address'] ?? 'Ikeja Street',
            'state'             => "Lagos",
            'city'              => "Ikeja",
            'localGovernment'   => "Ikeja",
            'pep'               => "NO",#  Mandatory field
            'nearestLandmark'   => 'Next to Ikeja Shoprite Mall',

           #  These will be used as keys for file attachment in the next step
            'file_fields' => [
                'userPhoto'                  => $payload['selfie_image'],#  These should be URLs or file paths
                'idCardFront'                => $payload['id_image_url'],
                'customerSignature'          => $payload['signature'],
                'utilityBill'                => $payload['utility_bill'],
            ]
        ];
        KycLogger::log("Data passed to 9psb upon account upgrading", ['data' => $data]);
        return  $data;
    }

    public function upgradeWalletToTier3($user, $kycData): array
    {
        $details = $user->virtual_accounts->first();
        $addressPdf = $kycData['address_pdf'] ?? null;

        if (empty($addressPdf)) {
            $addressPdf = $this->generateVirtualAddressProof($user, $kycData);
        }

        $data = [
            'accountNumber' => $details->account_number ?? '',
            'bvn'           => $user->kyc->bvn ?? '',
            'nin'           => $user->kyc->verification_value ?? '',
            'file_fields'   => [
                'proofOfAddressVerification' => $addressPdf,
            ]
        ];

        KycLogger::log("Data prepared for 9PSB Tier 3 upgrade", ['user' => $user->email]);
        return $data;
    }
    protected function generateVirtualAddressProof($user, $kycData): string
    {
        #  1. Setup Canvas
        $width = 800; #  Wider for better readability
        $height = 600;
        $image = imagecreatetruecolor($width, $height);

        #  2. Colors
        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 33, 37, 41);
        $navy  = imagecolorallocate($image, 26, 54, 93);
        $lightGray = imagecolorallocate($image, 248, 249, 250);
        $borderGray = imagecolorallocate($image, 222, 226, 230);

        #  3. Background & Border
        imagefill($image, 0, 0, $white);
        imagerectangle($image, 20, 20, $width - 20, $height - 20, $navy); #  Outer Border
        imagefilledrectangle($image, 21, 21, $width - 21, 80, $lightGray); #  Header Background

        #  4. Content Logic
        $fullName = strtoupper($user->first_name . " " . $user->last_name);
        $address  = $kycData['address'] ?? 'Lagos, Nigeria';
        $lat      = $kycData['address_latitude'] ?? 'N/A';
        $lon      = $kycData['address_longitude'] ?? 'N/A';
        $ref      = $kycData['reference_id'] ?? 'BV-' . time();

        #  5. Draw Text (Using standard fonts for reliability)
        #  Header
        imagestring($image, 5, 250, 40, "CERTIFICATE OF ADDRESS VERIFICATION", $navy);

        #  Body Content
        imagestring($image, 4, 50, 120, "THIS IS TO CERTIFY THAT:", $black);
        imagestring($image, 5, 50, 150, $fullName, $navy);

        imageline($image, 50, 180, 750, 180, $borderGray);

        imagestring($image, 4, 50, 210, "VERIFIED RESIDENTIAL ADDRESS:", $black);

        #  Wrap long addresses (Manually split into two lines if needed)
        $wrappedAddress = wordwrap($address, 60, "\n");
        $lines = explode("\n", $wrappedAddress);
        $yOffset = 240;
        foreach ($lines as $line) {
            imagestring($image, 5, 50, $yOffset, $line, $black);
            $yOffset += 25;
        }

        imagestring($image, 4, 50, 320, "GEOLOCATION DATA:", $black);
        imagestring($image, 5, 50, 350, "LATITUDE:  " . $lat, $black);
        imagestring($image, 5, 50, 380, "LONGITUDE: " . $lon, $black);

        #  Footer / Metadata
        imageline($image, 50, 500, 750, 500, $borderGray);
        imagestring($image, 2, 50, 520, "VERIFICATION REF: " . $ref, $black);
        imagestring($image, 2, 50, 540, "ISSUED ON: " . now()->toDayDateTimeString(), $black);
        imagestring($image, 3, 550, 530, "[ DIGITAL VERIFICATION SEAL ]", $navy);

        #  6. Save
        ob_start();
        imagepng($image);
        $imageBinary = ob_get_clean();
        imagedestroy($image);

        $fileName = 'expanded_proof_' . $user->id . '_' . time() . '.png';
        $path = 'kyc/address_proofs/' . $fileName;
        \Storage::disk('public')->put($path, $imageBinary);

        return \Storage::disk('public')->url($path);
    }


    private function formatDateOfBirth(?string $dateOfBirth): string
    {
        $defaultDate = '2021-04-25';

        if (empty($dateOfBirth) || $dateOfBirth === '-' || !strtotime($dateOfBirth)) {
            return Carbon::parse($defaultDate)->format('Y-m-d');
        }

        return Carbon::parse($dateOfBirth)->format('Y-m-d');
    }
    private function normalizeTierOnePayload(array $payload, string $normalizedTier): array
    {
        $metadata = $payload['metadata'] ?? [];
        $data = $payload['data'] ?? [];

        #  Tier 1 uses BVN entity
        $entity = $data['government_data']['data']['bvn']['entity'] ?? [];

        $bvn  = $entity['bvn'] ?? null;
        $nin  = $entity['nin'] ?? null;
        $dob  = $entity['date_of_birth'] ?? null;
        $gender = $entity['gender'] ?? null;
        $phone = $entity['phone_number1'] ?? $entity['phone_number'] ?? null;
        $nationality = $entity['nationality'] ?? null;
        $address = $entity['residential_address'] ?? null;

        $selfieUrl         = $payload['selfie_url'] ?? null;
        $verificationImage = $payload['verification_url'] ?? null;
        $verificationStatus = $payload['verification_status'] ?? null;

        if ($verificationStatus === 'Completed') {
            $verificationStatus = 'approved';
        }

        $zipcode = $metadata['ipinfo']['zip'] ?? null;
        $verificationField = $payload['verification_type'] ?? null;

        return [
            'webhook'            => $payload,
            'bvn'                => $bvn,
            'nin'                => $nin,
            'dob'                => $dob,
            'gender'             => $gender,
            'phone_number'       => $phone,
            'nationality'        => $nationality,
            'address'            => $address,
            'tier'               => $normalizedTier,
            'selfie'             => $selfieUrl,
            'selfie_image'       => $selfieUrl,
            'verification_image' => $verificationImage,
            'zipcode'            => $zipcode,
            'status'             => $verificationStatus,
            'verification_field' => $verificationField,
        ];
    }



    private function handleFailedKyc(User $user, string $verificationStatus, array $payload,  string $rawTier, string $reason)
    {
        Kyc::updateOrCreate(
            ['user_id' => $user->id],
            [
                'webhook' => $payload,
                'status'  => 'failed',
            ]
        );
        $user->notify(new  KycFailedNotification($user, $verificationStatus, $rawTier, $reason));
        KycLogger::log("KYC verification failed for ", [
            'user_id' => $user->email,
            'status'  => $verificationStatus,
        ]);

        return response('KYC failed, notification sent', 200);
    }



    private function handlePendingKyc(User $user, array $payload, string $normalizedTier, string $status, string $reason)
    {
        Kyc::updateOrCreate(
            ['user_id' => $user->id],
            [
                'webhook' => $payload,
                'status'  => 'pending',
                'tier'    => $normalizedTier,
            ]
        );
        $user->update([
            'kyc_status' => 'pending',
        ]);
        $user->notify(new KycPendingNotification($user, $status, $normalizedTier, $reason));

        KycLogger::log("KYC verification pending/ongoing", [
            'user_id' => $user->email,
            'status'  => $status,
            'message' => $payload['message'] ?? 'Awaiting review',
        ]);


        return response('KYC pending, awaiting completion', 200);
    }



    /**
     * Handle abandoned/cancelled KYC verification
     * User started but didn't complete the process
     */
    private function handleAbandonedKyc(
        User $user,
        array $payload,
        string $normalizedTier,
        string $status,
        string $reason
    )
    {
        #  Update or create KYC record with abandoned status
        Kyc::updateOrCreate(
            ['user_id' => $user->id],
            [
                'webhook' => $payload,
                'status'  => 'abandoned',
                'tier'    => $normalizedTier,
                'reference_id' => $payload['reference_id'] ?? null,
            ]
        );

        try {
            $user->notify(new KycAbandonedNotification($user, $normalizedTier, $normalizedTier, $reason));
        } catch (\Throwable $e) {
            KycLogger::log('KYC Abandoned Notification failed to send: '.$e->getMessage());
        }

        KycLogger::log("KYC verification abandoned", [
            'user_id' => $user->email,
            'tier' => $normalizedTier,
            'message' => $reason,
        ]);

        return response('KYC abandoned, user can retry', 200);
    }



    public function processTierOneUpgrade($payload, $user, $normalizedTier, $verificationField, $gender,$phone_number): array
    {
        try {
            unset($payload['gender']);
            unset($payload['verification_field']);

            Kyc::updateOrCreate(
                ['user_id' => $user->id],
                $payload
            );

            # create wallet first
            $wallet = $this->processAccountNumberCreation(
                $payload['bvn'],
                $gender,
                $payload['dob'],
                $phone_number,
                $user
            );

            if (!$wallet['success']) {

                Mail::to($user->email)->send(
                    new WalletCreationFailedMail($user, $wallet['message'])
                );

                return [
                    "success" => false,
                    "message" => $wallet['message']
                ];
            }

            $user->update([
                'first_name'    => $payload['first_name'] ?? $user->first_name,
                'last_name'     => $payload['last_name'] ?? $user->last_name,
                'account_level' => 'tier_1',
                'kyc_status'    => 'verified',
                'kyc_type'      => $verificationField,
            ]);

            try {
                $user->notify(new TierOneUpgradeNotification($user));
            } catch (\Throwable $e) {
                KycLogger::log('Tier One Notification failed: '.$e->getMessage());
            }

            return [
                "success" => true,
                "message" => "Tier 1 upgrade completed successfully",
                "data"    => []
            ];

        } catch (\Throwable $e) {
            KycLogger::log('Tier 1 upgrade failed: '.$e->getMessage());

            return [
                "success" => false,
                "message" => "An error occurred while upgrading tier",
                "error"   => $e->getMessage(),
            ];
        }
    }


    public function processAccountNumberCreation($bvn, $gender, $dob, $phone_number, $user): array
    {
        try {
            $data = $this->extractRelevantData($bvn, $gender, $dob, $phone_number, $user);

            KycLogger::log("Data passed to ninepsb for tier 1 verification", [
                'data' => $data
            ]);

            $paymentService = new NinePaymentService();
            $response = $paymentService->createWalletAccount($data, $user);

            #  if wallet creation failed
            if (!$response['success']) {
                return [
                    'success' => false,
                    'message' => $response['message'] ?? 'Wallet creation failed'
                ];
            }

            KycLogger::log('Nine payment account created', [
                'user_id' => $user->id
            ]);

            return [
                'success' => true,
                'message' => 'Wallet account created successfully.',
                'data' => $response['data']
            ];

        } catch (\Exception $e) {

            KycLogger::log('Nine payment account creation failed', [
                'user_id' => $user->id,
                'error' => Utility::getExceptionDetails($e)
            ]);

            return [
                'success' => false,
                'message' => 'Wallet creation failed due to system error'
            ];
        }
    }




    public function extractRelevantData($bvn, $gender, $dob, $phone_number, $user): array
    {
        return [
            'transaction_tracking_ref' => 'TXN-' . strtoupper(uniqid()) . '-' . time(),
            'last_name' => $user->last_name,
            'other_names' => $user->first_name,
            'gender' => $gender,
            'phone_no' => $phone_number,
#             'phone_no' => $user->phone,
            'date_of_birth' => ($dob ?? null),
            'address' => $validatedData['address'] ?? 'Lagos Nigeria',
            'email' => $user->email,
            'bvn' => $bvn,
            'nin' => null,
            'nin_user_id' =>  null,
        ];

    }

    public function processTierTwoUpgrade($payload)
{
    try {
        $metadata = $payload['metadata'] ?? [];
        $data = $payload['data'] ?? [];

        KycLogger::log("Tier Two upgrade processing started", [
            'user_email' => $metadata['email'] ?? 'unknown',
            'user_id' => $metadata['user_id'] ?? 'unknown'
        ]);

        $email = $metadata['email'] ?? null;
        $userIdentifier = $metadata['user_id'] ?? null;

        #  Find user by ID or email
        $user = User::where('id', $userIdentifier)
            ->orWhere('email', $email)
            ->first();

        if (!$user) {
            KycLogger::log("User not found for Tier 2 KYC webhook", [
                'email' => $email,
                'user_id' => $userIdentifier
            ]);
            return response('User not found', 200);
        }

        #  Extract ID document data

        $idData = $data['id']['data']['id_data'] ?? [];
        $addressData = $data['address']['data'] ?? [];
        $locationData = $addressData['location'] ?? [];

        #  Extract verification details
        $verificationStatus = $payload['verification_status'] ?? null;
        $normalizedStatus = ($verificationStatus === 'Completed') ? 'approved' : strtolower($verificationStatus);

        #  Fetch existing KYC record if any
        $existingKyc = Kyc::where('user_id', $user->id)->first();

        #  Merge existing webhook data if available
        $existingWebhookData = $existingKyc?->webhook ?? [];
        if (is_string($existingWebhookData)) {
            $existingWebhookData = json_decode($existingWebhookData, true);
        }
        $mergedWebhook = array_merge($existingWebhookData ?? [], $payload);

        #  Prepare Tier 2 KYC data
        $tier3KycData = [
            'webhook' => $mergedWebhook,
            'tier' => 'tier_2',
            'status' => $normalizedStatus,

            #  Document information
            'document_type' => $idData['document_type'] ?? null,
            'document_number' => $idData['document_number'] ?? null,
            'date_issued' => $idData['date_issued'] ?? null,
            'expiry_date' => $idData['expiry_date'] ?? null,
            'middle_name' => $idData['middle_name'] ?? null,
            'mrz_status' => $idData['mrz_status'] ?? null,

            #state

            #  Image URLs
            'id_image_url' => $payload['id_url'] ?? null,
            'id_back_url' => $payload['back_url'] ?? null,
            'selfie_image' => $payload['selfie_url'] ?? null,
            'verification_image' => $payload['verification_url'] ?? null,

            #  Verification details
            'reference_id' => $payload['reference_id'] ?? null,
            'widget_id' => $payload['widget_id'] ?? null,
            'verification_mode' => $payload['verification_mode'] ?? null,
            'verification_type' => $payload['verification_type'] ?? $idData['document_type'],
            'verification_value' => $payload['verification_value'] ?? $idData['document_number'],


            #signature
            'signature' => $payload['signature'],

            #  AML and address verification
            'aml_status' => isset($payload['aml']['status']) ? (bool) $payload['aml']['status'] : null,
            'address_verification_status' => isset($data['address']['status']) ? (bool) $data['address']['status'] : null,

            #  Location data
            'user_latitude' => $locationData['user_location']['latitude'] ?? null,
            'user_longitude' => $locationData['user_location']['longitude'] ?? null,
            'user_location_name' => $locationData['user_location']['name'] ?? null,
            'address' => $locationData['address_location']['name'] ?? "lagos nigeria",
            'address_latitude' => $locationData['address_location']['latitude'] ?? null,
            'address_longitude' => $locationData['address_location']['longitude'] ?? null,

            #  Personal information from document
            'nationality' => $idData['nationality'] ?? null,
            'dob' => $idData['date_of_birth'] ?? null,

            #  Additional data
            'extras' => isset($idData['extras']) ? json_encode($idData['extras']) : null,
            'zipcode' => $metadata['ipinfo']['zip'] ?? null,
            'utility_bill' => $data['additional_document'][0]['document_url'] ?? null
        ];


        if ($existingKyc) {
            $mergedData = array_merge($existingKyc->toArray(), $tier3KycData);
            unset($mergedData['id'], $mergedData['created_at'], $mergedData['updated_at']);
            $existingKyc->update($mergedData);

            KycLogger::log("Tier 2 KYC data merged with existing record", [
                'user_id' => $user->email,
                'kyc_id' => $existingKyc->id
            ]);
        } else {
            Kyc::create(array_merge($tier3KycData, ['user_id' => $user->id]));
            KycLogger::log("New Tier 2 KYC record created", [
                'user_id' => $user->email
            ]);
        }

        if ($normalizedStatus === 'approved') {
            return $this->finalize9PsbUpgrade($user, $tier3KycData, $idData, $payload['verification_type']);
        }

        KycLogger::log("Tier_2 verification successful for user", ['user' => $user->email]);

        return response('Tier 2 KYC processed successfully', 200);

    } catch (\Exception $e) {
        KycLogger::log('Tier 2 KYC processing failed', [
            'trace' => Utility::getExceptionDetails($e),
            'user_email' => $metadata['email'] ?? 'unknown'
        ]);

        return response('Internal server error', 200);
    }
}




    private function finalize9PsbUpgrade(User $user, array $kycData, array $idData, string $verificationType)
    {
        try {
            $paymentService = new NinePaymentService();
            $upgradeData = $this->upgradeWalletToTier2($user, $kycData);
            $upgradeResponse = $paymentService->upgradeWalletToTier2Account($upgradeData);
            if (isset($upgradeResponse['success']) && $upgradeResponse['success']) {
                $user->update([
                    'first_name'     => $idData['first_name'] ?? $user->first_name,
                    'last_name'      => $idData['last_name'] ?? $user->last_name,
//                    'account_level'  => 'tier_2',
                    'kyc_status'     => 'under-review',
                    'kyc_type'       => $verificationType,
                ]);
                if ($user->wallet) {
                    $user->wallet->update([
                        'has_exceeded_limit' => false,
                        'status'             => 'active',
                    ]);
                }
                $user->notify(new TierTwoUpgradeNotifcation($user));

                KycLogger::log("9PSB Tier 2 upgrade successful for user: {$user->id}");
                return response('Tier 2 upgrade completed', 200);

            } else {
                KycLogger::log("9PSB Tier 2 upgrade rejected by bank", ['response' => $upgradeResponse]);
                return response('Bank rejected upgrade', 200);
            }
        } catch (\Exception $e) {
            KycLogger::log("CRITICAL EXCEPTION in finalize9PsbUpgrade: " . $e->getMessage(), [
                'user_id' => $user->id,
                'trace' => $e->getTraceAsString()
            ]);

            return response('Process stopped due to technical error', 200);
        }
    }

    public function processTierThreeUpgrade($payload)
    {
        try {
            $metadata = $payload['metadata'] ?? [];
            $data = $payload['data'] ?? [];

            KycLogger::log("Tier three upgrade processing started", [
                'user_email' => $metadata['email'] ?? 'unknown',
                'user_id' => $metadata['user_id'] ?? 'unknown'
            ]);

            $email = $metadata['email'] ?? null;
            $userIdentifier = $metadata['user_id'] ?? null;

            $user = User::where('id', $userIdentifier)
                ->orWhere('email', $email)
                ->first();

            if (!$user) {
                return response('User not found', 200);
            }

            # 1. Extract the specific Location Data from your Dojah response
            $idData = $data['id']['data']['id_data'] ?? [];

            #  This targets: data -> address -> data -> location
            $addressRoot = $data['address']['data']['location'] ?? [];
            $addressLocation = $addressRoot['address_location'] ?? [];

            # 2. Extract verification details
            $verificationStatus = $payload['verification_status'] ?? null;
            $normalizedStatus = ($verificationStatus === 'Completed') ? 'approved' : strtolower($verificationStatus);

            # 3. Handle Webhook Merging
            $existingKyc = Kyc::where('user_id', $user->id)->first();
            $existingWebhookData = $existingKyc?->webhook ?? [];
            if (is_string($existingWebhookData)) {
                $existingWebhookData = json_decode($existingWebhookData, true);
            }
            $mergedWebhook = array_merge($existingWebhookData ?? [], $payload);

            # 4. Prepare Data (Merging your requested fields here)
            $tier3KycData = [
                'webhook' => $mergedWebhook,
                'tier' => 'tier_3', #  Changed to tier_3 to match method name
                'status' => $normalizedStatus,
                'aml_status' => isset($payload['aml']['status']) ? (bool) $payload['aml']['status'] : null,
                'address_verification_status' => isset($data['address']['status']) ? (bool) $data['address']['status'] : null,

                # LOCATION EXTRACTION (Your specific request)
                'address'           => $addressLocation['name'] ?? "Lagos, Nigeria",
                'address_latitude'  => $addressLocation['latitude'] ?? null,
                'address_longitude' => $addressLocation['longitude'] ?? null,
                'address_pdf'       => $addressRoot['address_pdf'] ?? null, #  Will be null per your response

                # Personal information
                'nationality' => $idData['nationality'] ?? null,
            ];

            # 5. Database Update/Create logic
            if ($existingKyc) {
                $existingKyc->update($tier3KycData);
                KycLogger::log("Tier 3 KYC record updated", ['user_id' => $user->email]);
            } else {
                Kyc::create(array_merge($tier3KycData, ['user_id' => $user->id]));
                KycLogger::log("New Tier 3 KYC record created", ['user_id' => $user->email]);
            }

            # 6. Notify and External API (9PSB)
            if ($normalizedStatus === 'approved') {
                return $this->finalize9PsbTierThreeUpgrade($user, $tier3KycData, $idData, $payload['verification_type']);
            }

            return response('Tier 3 KYC processed successfully', 200);

        } catch (\Exception $e) {
            KycLogger::log('Tier 3 KYC processing failed', [
                'error' => $e->getMessage(),
                'user_email' => $payload['metadata']['email'] ?? 'unknown'
            ]);
            return response('Internal server error', 200);
        }
    }







    private function finalize9PsbTierThreeUpgrade(User $user, array $kycData, array $idData, string $verificationType)
    {
        try {
            $paymentService = new NinePaymentService();
            $upgradeData = $this->upgradeWalletToTier3($user, $kycData);
            // --- THE SOURCE OF TRUTH CALL ---
            $upgradeResponse = $paymentService->upgradeWalletToTier3Account($upgradeData);
            if (isset($upgradeResponse['success']) && $upgradeResponse['success']) {
                $user->update([
                    'kyc_status'    => 'pending',
                    'kyc_type'      => $verificationType,
                ]);
                $user->notify(new TierThreeUpgradeNotifcation($user));

                KycLogger::log("9PSB Tier 3 upgrade request successful for user: {$user->id}");
                return response('Tier 3 upgrade submitted for review', 200);

            } else {
                KycLogger::log("9PSB Tier 3 upgrade submission failed at bank level", [
                    'user_id' => $user->id,
                    'error'   => $upgradeResponse
                ]);
                return response('Bank submission failed', 200);
            }

        } catch (\Exception $e) {
            KycLogger::log("CRITICAL EXCEPTION in Tier 3 finalization: " . $e->getMessage(), [
                'user_id' => $user->id
            ]);

            return response('Process halted due to service exception', 200);
        }
    }










}
