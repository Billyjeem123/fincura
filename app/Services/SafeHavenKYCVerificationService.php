<?php

namespace App\Services;

use App\Helpers\KycLogger;
use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Models\Kyc;
use App\Models\User;
use App\Notifications\KycAbandonedNotification;
use App\Notifications\KycFailedNotification;
use App\Notifications\KycPendingNotification;
use App\Notifications\TierOneUpgradeNotification;
use App\Notifications\TierTwoUpgradeNotifcation;

class SafeHavenKYCVerificationService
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


        if ($normalizedTier === 'tier_2') {
            $kycData = $this->normalizeTierTwoPayload($payload, $normalizedTier);
            return $this->processTierTwoUpgrade($kycData, $user, $normalizedTier, $kycData['verification_field'],$kycData['verification_identity']);
        }



        return response('KYC processed successfully', 200);


    }





    private function normalizeTierTwoPayload(array $payload, string $normalizedTier): array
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
        if (!empty($nin)) {
            $verificationIdentity = $nin;
        } else {
            $verificationIdentity = $bvn;
        }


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
            'verification_identity' => $verificationIdentity,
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


    /**
     * @throws \Exception
     */
    public function processTierTwoUpgrade($payload, $user, $normalizedTier, $verificationField, $verificationIdentity): array
    {
        try {
            unset($payload['gender']);
            unset($payload['verification_field']);
            unset($payload['verification_identity']);
//            Kyc::updateOrCreate(
//                ['user_id' => $user->id],
//                $payload
//            );
            $user->update([
                'first_name'    => $payload['first_name'] ?? $user->first_name,
                'last_name'     => $payload['last_name'] ?? $user->last_name,
                'account_level' => $normalizedTier,
                'kyc_status'    => 'verified',
                'kyc_type'      => $verificationField,
            ]);



            $this->processAccountNumberCreation(
                $payload,
                $user
            );
            try {
             //   $user->notify(new TierTwoUpgradeNotifcation($user));
            } catch (\Throwable $e) {
                KycLogger::log('Tier One Notification failed: '.$e->getMessage());
            }
            return [
                "success" => true,
                "message" => "Tier 2 upgrade completed successfully",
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

    /**
     * @throws \Exception
     */



    /**
     * @throws \Exception
     */
    public function processAccountNumberCreation($webhookData, $user): array
    {
        try {
            $customerData = $this->extractRelevantData($webhookData, $user);

            $paymentService = new SafeHavenApiService();
            $response = $paymentService->createCustomerAccount($customerData,$user);

            // CHECK IF THE SERVICE RETURNED AN ERROR
            if (isset($response['error'])) {
                return [
                    'success' => false,
                    'message' => $response['error'],
                    'data' => null
                ];
            }

            return [
                'success' => true,
                'message' => 'Wallet account created successfully.',
                'data' => $response
            ];

        } catch (\Exception $e) {
            PaymentLogger::log('Safe Haven payment account creation failed', [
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



    public function upgradeWalletToTier1($user, $bvn): array
    {
        $details = $user->virtual_card;

        # Convert selfie URL to Base64
        $selfieBase64 = null;
        if (!empty($user->kyc->selfie)) {
            $imageContents = file_get_contents($user->kyc->selfie); #  fetch image from URL
            $selfieBase64 = base64_encode($imageContents);
        }

        return [
            'accountNumber' => $details->account_number,
            'bvn'           => $bvn,
            'nin'           => null,
            'accountName'   => $details->account_name,
            'phoneNumber'   => $user->phone,
            'tier'          => 1,
            'email'         => $user->email,
            'userPhoto'     => $selfieBase64,
        ];
    }







    public function extractRelevantData(array $data, $user): array
    {
        $idType = $data['webhook']['id_type'] ?? $data['id_type'] ?? null;

        $identity = null;
        $dob = null;
        $gender = null;
        $phone = null;
        $identityNumber = null;

        if ($idType === 'BVN' && isset($data['webhook']['data']['government_data']['data']['bvn']['entity'])) {
            $entity = $data['webhook']['data']['government_data']['data']['bvn']['entity'];
            $identityNumber = $entity['bvn'] ?? null;
            $dob = $entity['date_of_birth'] ?? null;
            $gender = $entity['gender'] ?? null;
            $phone = $entity['phone_number1'] ?? null;
        }

        if ($idType === 'NIN' && isset($data['webhook']['data']['government_data']['data']['nin']['entity'])) {
            $entity = $data['webhook']['data']['government_data']['data']['nin']['entity'];
            $identityNumber = $entity['nin'] ?? null;
            $dob = $entity['date_of_birth'] ?? null;
            $gender = $entity['gender'] ?? null;
            $phone = $entity['telephoneno'] ?? null;
        }

        return [
            'last_name' => $user->last_name,
            'other_names' => $user->first_name,
            'gender' => $gender,
//            'phone_number' => $phone ?? $user->phone,
            'phone_number' => "2348117283226",
            'date_of_birth' => $dob,
            'address' => $user->address ?? 'Lagos, Nigeria',
            'email' => $user->email,
            'verification_number' => $identityNumber,
            'verification_type' => $idType, // BVN or NIN
        ];
    }







}
