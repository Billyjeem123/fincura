<?php

namespace App\Http\Controllers\v1\Webhook;

use App\Events\UserVerifiedForNomba;
use App\Helpers\KycLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\Kyc;
use App\Models\Settings;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Notifications\KycAbandonedNotification;
use App\Notifications\KycFailedNotification;
use App\Notifications\KycPendingNotification;
use App\Notifications\TierOneUpgradeNotification;
use App\Notifications\TierThreeUpgradeNotifcation;
use App\Notifications\TierTwoUpgradeNotifcation;
use App\Services\ImageUrlConverter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DojahWebhookController extends Controller
{

    public  $converter;

    public function __construct(ImageUrlConverter $converter)
    {
        $this->converter = $converter;

    }

    public function dojahWebhook(Request $request)
    {
        try {
            // Fail-closed webhook authentication (HMAC-SHA256 or shared secret)
            $secret = (string) (config('services.dojah.webhook_secret') ?: config('services.dojah.sec_key', ''));
            if ($secret === '') {
                KycLogger::log('Dojah webhook rejected: webhook secret not configured', ['ip' => $request->ip()]);
                return response()->json(['status' => false, 'message' => 'Webhook secret not configured'], 401);
            }

            $providedSignature = (string) ($request->header('X-Dojah-Signature') ?? $request->header('X-Webhook-Signature') ?? '');
            $expectedSignature = hash_hmac('sha256', $request->getContent(), $secret);

            if ($providedSignature === '' || !hash_equals($expectedSignature, $providedSignature)) {
                KycLogger::log('Dojah webhook rejected: invalid or missing signature', ['ip' => $request->ip()]);
                return response()->json(['status' => false, 'message' => 'Unauthorized webhook'], 401);
            }

            $payload = $request->all();
            KycLogger::log("dojah webhook received", ['event' => $payload['verification_status'] ?? null]);

            $metadata = $payload['metadata'] ?? [];
            $data = $payload['data'] ?? [];

            $email = $metadata['email'] ?? null;
            $userIdentifier = $metadata['user_id'] ?? null;

            #  Normalize tier (e.g. "Tier 2" -> "tier_2")
            $rawTier = $metadata['tier'] ?? null;
            $normalizedTier = $rawTier ? strtolower(str_replace(' ', '_', $rawTier)) : null;

            #  Only process tier_2 or tier_3
            if (!in_array($normalizedTier, ['tier_1', 'tier_2', 'tier_3'])) {
                KycLogger::log("Unsupported tier received", ['tier' => $normalizedTier]);
                return response('Tier not supported', 200);
            }

            #  Find user by ID or email
            $user = User::where('id', $userIdentifier)
                ->orWhere('email', $email)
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
                return $this->processTierOneUpgrade($payload);
            }



            if ($normalizedTier === 'tier_2') {
                return $this->processTierTwoUpgrade($payload);
            }

            if ($normalizedTier === 'tier_3') {
                return $this->processTierThreeUpgrade($payload);
            }

            return response('KYC processed successfully', 200);

        } catch (\Exception $e) {
            KycLogger::log('KYC Webhook processing failed', [
                'error' => $e->getMessage(),
            ]);
            return response('Internal server error', 200);
        } catch (\Throwable $e) {
            KycLogger::log('Throwable error in webhook', [
                'error' => $e->getMessage(),
            ]);

            return response('Internal server error', 200);
        }
    }


    public function createVerifiedPaymentAccount($user, $validatedData): void
    {
        $preferredProvider = strtolower((string) Settings::get('preferred_provider', 'safehaven'));
        $accountTrigger = Settings::get('nomba_account_trigger', 'tier_1');

        // Nomba virtual account provisioning on Tier 1 KYC verification
        if ($preferredProvider === 'nomba' && $accountTrigger === 'tier_1') {
            event(new UserVerifiedForNomba($user, $validatedData));
        }

        // KoraPay NGN Virtual Bank Account provisioning on Tier 1 BVN verification
        if ($preferredProvider === 'korapay') {
            $bvn = $validatedData['bvn'] ?? $validatedData['bvn_number'] ?? null;
            $nin = $validatedData['nin'] ?? null;
            \App\Jobs\CreateKoraPayVirtualAccountJob::dispatch($user, $bvn, $nin);
        }
    }

    public function processTierOneUpgrade($payload)
    {
        try {
            $metadata = $payload['metadata'] ?? [];
            $data = $payload['data'] ?? [];

            // 1. Identify verification type dynamically
            $verificationType = strtoupper($payload['verification_type'] ?? $payload['id_type'] ?? '');
            $govData = $data['government_data']['data'] ?? [];

            $rawEntity = [];
            if ($verificationType === 'NIN') {
                $rawEntity = $govData['nin']['entity'] ?? [];
            } elseif ($verificationType === 'BVN') {
                $rawEntity = $govData['bvn']['entity'] ?? [];
            }

            if (empty($rawEntity)) {
                KycLogger::log("Invalid or empty identity entity data received", ['type' => $verificationType]);
                return response('Invalid identity structure', 200); // return 200 to acknowledge webhook safely
            }

            // 2. Normalize identity field variations
            $entityData = [
                'customer'            => $rawEntity['customer'] ?? null,
                'id_number'           => $rawEntity['bvn'] ?? $rawEntity['nin'] ?? null,
                'first_name'          => $rawEntity['first_name'] ?? $rawEntity['firstname'] ?? null,
                'last_name'           => $rawEntity['last_name'] ?? $rawEntity['surname'] ?? null,
                'middle_name'         => $rawEntity['middle_name'] ?? $rawEntity['middlename'] ?? null,
                'gender'              => $rawEntity['gender'] ?? null,
                'date_of_birth'       => $rawEntity['date_of_birth'] ?? $rawEntity['birthdate'] ?? null,
                'phone_1'             => $rawEntity['phone_number1'] ?? $rawEntity['phone_number'] ?? $rawEntity['telephoneno'] ?? null,
                'phone_2'             => $rawEntity['phone_number2'] ?? null,
                'email'               => $rawEntity['email'] ?? null,
                'enrollment_bank'     => $rawEntity['enrollment_bank'] ?? null,
                'lga_of_origin'       => $rawEntity['lga_of_origin'] ?? $rawEntity['origin_lga'] ?? null,
                'state_of_origin'     => $rawEntity['state_of_origin'] ?? $rawEntity['origin_state'] ?? null,
                'lga_of_residence'    => $rawEntity['lga_of_residence'] ?? $rawEntity['residence_lga'] ?? null,
                'state_of_residence'  => $rawEntity['state_of_residence'] ?? $rawEntity['residence_state'] ?? null,
                'residential_address' => $rawEntity['residential_address'] ?? $rawEntity['residence_address_line_1'] ?? null,
                'marital_status'      => $rawEntity['marital_status'] ?? null,
                'nationality'         => $rawEntity['nationality'] ?? null,
                'watch_listed'        => $rawEntity['watch_listed'] ?? 'NO',
                'image_url'           => $rawEntity['image_url'] ?? null,
            ];

            $selfieData = $data['selfie']['data'] ?? [];
            $ipInfo = $metadata['ipinfo'] ?? [];

            KycLogger::log("Tier one upgrade processing started via {$verificationType}", [
                'user_id' => $metadata['user_id'] ?? 'unknown'
            ]);

            $user = User::where('id', $metadata['user_id'])
                ->orWhere('email', $metadata['email'])
                ->first();

            if (!$user) return response('User not found', 200);

            $lock = Cache::lock('processing_kyc_' . $user->id, 10);
            if (!$lock->get()) {
                KycLogger::log("Duplicate request blocked: KYC processing in progress", [
                    'user_id' => $metadata['user_id'] ?? 'unknown'
                ]);
                return response('Processing in progress...', 200);
            }

            $verificationStatus = $payload['verification_status'] ?? null;
            $normalizedStatus = ($verificationStatus === 'Completed') ? 'approved' : 'pending';

            // 3. Process Selfie Image URL defensively
            $savedSelfieImage =   isset($payload['selfie_url']) ? $this->converter->saveImageFromUrl($payload['selfie_url']) : null;

            # Map to your existing database columns schema
            $tier1Data = [
                'tier' => 'tier_1',
                'status' => $normalizedStatus,
                'webhook' => $payload,

                # Unified Data saved into your existing fields
                'bv_customer_id'         => $entityData['customer'],
                'bv_is_available'        => true,
                'bv_number'              => $entityData['id_number'],
                'bv_first_name'          => $entityData['first_name'],
                'bv_last_name'           => $entityData['last_name'],
                'bv_middle_name'         => $entityData['middle_name'],
                'bv_gender'              => $entityData['gender'],
                'bv_dob'                 => $entityData['date_of_birth'],
                'bv_phone_1'             => $entityData['phone_1'],
                'bv_phone_2'             => $entityData['phone_2'],
                'bv_email'               => $entityData['email'],
                'bv_enrollment_bank'     => $entityData['enrollment_bank'],
                'bv_lga_of_origin'       => $entityData['lga_of_origin'],
                'bv_state_of_origin'     => $entityData['state_of_origin'],
                'bv_lga_of_residence'    => $entityData['lga_of_residence'],
                'bv_state_of_residence'  => $entityData['state_of_residence'],
                'bv_residential_address' => $entityData['residential_address'],
                'bv_marital_status'      => $entityData['marital_status'],
                'bv_nationality'         => $entityData['nationality'],
                'bv_watch_listed'        => $entityData['watch_listed'],
                'bv_image_url'           => $entityData['image_url'],

                # Image Storage & Verification Metrics
                'selfie_image'           => $savedSelfieImage,
                'match_score'            => $selfieData['match_score'] ?? null,
                'liveness_score'         => $selfieData['liveness_score'] ?? null,
                'reference_id'           => $payload['reference_id'] ?? null,
                'verification_type'      => $verificationType,
                'verification_mode'      => $payload['verification_mode'] ?? null,

                # Metadata & Location
                'ip_address'             => $ipInfo['query'] ?? null,
                'isp'                    => $ipInfo['isp'] ?? null,
                'city'                   => $ipInfo['city'] ?? null,
                'region'                 => $ipInfo['region_name'] ?? null,
                'user_latitude'          => $ipInfo['lat'] ?? null,
                'user_longitude'         => $ipInfo['lon'] ?? null,
            ];

            # Update or Create KYC Record
            Kyc::updateOrCreate(
                ['user_id' => $user->id],
                $tier1Data
            );

            # Update User Profile Safely (with default fallback to current value)
            $user->update([
                'first_name'    => $entityData['first_name'] ?? $user->first_name,
                'last_name'     => $entityData['last_name'] ?? $user->last_name,
                'kyc_status'    => ($normalizedStatus === 'approved') ? 'verified' : 'pending',
                'account_level' => 'tier_1',
            ]);

            $validatedData = [
                'first_name'   => $entityData['first_name'],
                'last_name'    => $entityData['last_name'],
                'email'        => $user->email ?? $entityData['email'],
                'phone_number' => $entityData['phone_1'],
                'bvn'          => $entityData['id_number'], // Nomba virtual accounts will consume this identification value
            ];

           $this->createVerifiedPaymentAccount($user, $validatedData);

            if ($normalizedStatus === 'approved') {
                $user->notify(new TierOneUpgradeNotification($user));
            }

            KycLogger::log("Tier_1 verification successful via {$verificationType} for user", ['user' => $user->email]);

            return response('Tier 1 KYC processed successfully', 200);

        } catch (\Exception $e) {
            KycLogger::log('Tier 1 Error', ['msg' => $e->getMessage(), 'line' => $e->getLine()]);
            return response('Error', 500);
        }
    }

       public function processTierTwoUpgrade($payload)
    {
        try {
            $metadata = $payload['metadata'] ?? [];
            $data = $payload['data'] ?? [];
            $idData = $data['id']['data']['id_data'] ?? [];
            $selfieData = $data['selfie']['data'] ?? [];
            $ipInfo = $metadata['ipinfo'] ?? [];

            KycLogger::log("Tier two upgrade processing started", [
                'user_id' => $metadata['user_id'] ?? 'unknown'
            ]);

            $user = User::where('id', $metadata['user_id'])
                ->orWhere('email', $metadata['email'])
                ->first();

            if (!$user) return response('User not found', 200);

            $verificationStatus = $payload['verification_status'] ?? null;
            $normalizedStatus = ($verificationStatus === 'Completed') ? 'approved' : 'pending';

            # Prepare Tier 2 Data
            $tier2Data = [
                'tier' => 'tier_2',
                'status' => $normalizedStatus,
                'webhook' => $payload, // Ensure your model casts this to JSON

                # Identification
                'document_type' => $idData['document_type'] ?? null,
                'document_number' => $idData['document_number'] ?? $payload['verification_value'],
                'first_name' => $idData['first_name'] ?? null,
                'last_name' => $idData['last_name'] ?? null,
                'middle_name' => $idData['middle_name'] ?? null,
                'dob' => $idData['date_of_birth'] ?? null,
                'nationality' => $idData['nationality'] ?? null,

                # Image Conversion & Storage
                'id_image_url' => isset($payload['id_url']) ? $this->converter->saveImageFromUrl($payload['id_url']) : null,
                'selfie_image' => isset($payload['selfie_url']) ? $this->converter->saveImageFromUrl($payload['selfie_url']) : null,
                'id_back_url' => isset($payload['back_url']) ? $this->converter->saveImageFromUrl($payload['back_url']) : null,

                # Verification Metrics
                'match_score' => $selfieData['match_score'] ?? null,
                'liveness_score' => $selfieData['liveness_score'] ?? null,
                'reference_id' => $payload['reference_id'] ?? null,
                'verification_type' => $payload['verification_type'] ?? null,
                'verification_mode' => $payload['verification_mode'] ?? null,


                'nin' => $selfieData['verification_value'] ?? null,

                # Metadata & Location
                'ip_address' => $ipInfo['query'] ?? null,
                'isp' => $ipInfo['isp'] ?? null,
                'city' => $ipInfo['city'] ?? null,
                'region' => $ipInfo['region_name'] ?? null,
                'user_latitude' => $ipInfo['lat'] ?? null,
                'user_longitude' => $ipInfo['lon'] ?? null,
            ];

            # Update or Create KYC Record
            $kyc = Kyc::updateOrCreate(
                ['user_id' => $user->id],
                $tier2Data
            );

            # Update User Profile
            $user->update([
                'kyc_status'    => 'verified',
                'account_level' => 'tier_2',
            ]);


            # Wallet Logic (Unlocking if restricted)
            if ($user->wallet && $user->wallet->has_exceeded_limit && $normalizedStatus === 'approved') {
                $user->wallet->update(['status' => 'active', 'has_exceeded_limit' => false]);
            }

            if ($normalizedStatus === 'approved') {
                try {
                    KycLogger::log("Attempting to send Tier 2 Verification Notification", ['user' => $user->email]);
                    $user->notify(new TierTwoUpgradeNotifcation($user));
                    KycLogger::log("Tier 2 Verification Notification dispatched successfully", ['user' => $user->email]);
                } catch (\Throwable $e) {
                    KycLogger::error("Failed to send Tier 2 Upgrade Notification", [
                        'user' => $user->email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            KycLogger::log("Tier_2 verification successful for user", ['user' => $user->email]);


            return response('Tier 2 KYC processed successully', 200);

        } catch (\Exception $e) {
            KycLogger::log('Tier 2 Error', ['msg' => $e->getMessage()]);
            return response('Error', 500);
        }
    }

        private function handleFailedKyc(User $user, string $verificationStatus, array $payload,  string $rawTier, string $reason)
    {

        $user->notify(new  KycFailedNotification($user, $verificationStatus, $rawTier, $reason));
        KycLogger::log("KYC verification failed for ", [
            'user_id' => $user->email,
            'status'  => $verificationStatus,
        ]);

        return response('KYC failed, notification sent', 200);
    }



    private function handlePendingKyc(User $user, array $payload, string $normalizedTier, string $status, string $reason)
    {

        // Optional: Send a "verification in progress" notification instead
        $user->notify(new KycPendingNotification($user, $status, $normalizedTier, $reason));

        KycLogger::log("KYC verification pending/ongoing", [
            'user_id' => $user->email,
            'status'  => $status,
            'message' => $payload['message'] ?? 'Awaiting review',
        ]);

        return response('KYC pending, awaiting completion', 200);
    }



    public function processTierThreeUpgrade($payload)
    {
        $mode = Settings::get('tier_three_verification_mode', 'passport');

        if ($mode === 'passport') {
            return $this->processTierThreePassportVerification($payload);
        }

        return $this->processTierThreeAddressVerification($payload);
    }

    public function processTierThreeAddressVerification($payload)
    {
        try {
            $metadata = $payload['metadata'] ?? [];
            $data = $payload['data'] ?? [];
            $ipInfo = $metadata['ipinfo'] ?? [];

            // Extract the new Dojah address structures safely
            $addressData = $data['address']['data']['location'] ?? [];
            $utilityBillObj = $addressData['utility_bill'] ?? [];
            $proofOfAddressObj = $addressData['proof_of_address'] ?? [];

            // Find User using metadata payload values
            $user = User::where('id', $metadata['user_id'] ?? null)
                ->orWhere('email', $metadata['email'] ?? null)
                ->first();

            if (!$user) return response('User not found', 200);

            // Handle verification status mapping
            $verificationStatus = $payload['verification_status'] ?? null;
            $normalizedStatus = (in_array($verificationStatus, ['Completed', 'Passed'])) ? 'approved' : 'pending';

            # Process and Store Images using the Converter Service
            $utilityBillUrl = null;
            if (!empty($utilityBillObj['utility_bill_image'])) {
                $utilityBillUrl = $this->converter->saveImageFromUrl($utilityBillObj['utility_bill_image']);
            }

            $houseImageUrl = null;
            if (!empty($proofOfAddressObj['house_image'])) {
                $houseImageUrl = $this->converter->saveImageFromUrl($proofOfAddressObj['house_image']);
            }

            # Prepare Tier 3 KYC data mapping to your existing DB layout
            $tier3KycData = [
                'tier' => 'tier_3',
                'status' => $normalizedStatus,
                'webhook' => $payload,

                # Document Data & Dates
                'document_type' => 'Utility Bill',
                'document_number' => $payload['verification_value'] ?? $payload['reference_id'] ?? null,
                'date_issued' => $utilityBillObj['date'] ?? null,
                'utility_bill' => $utilityBillUrl,

                # Image Conversions mapped to older columns to prevent schema modifications
//                'id_image_url' => $utilityBillUrl,
                'id_back_url' => $houseImageUrl, // Saving outside gate/house snapshot into back url layout
                'additional_doc_url' => $utilityBillUrl,
                'verification_image' => $payload['verification_url'] ?? null,

                # Location & Network (Tier 3 strict mapping)
                'ip_address' => $ipInfo['query'] ?? null,
                'isp' => $ipInfo['isp'] ?? null,
                'timezone' => $ipInfo['timezone'] ?? null,
                'as_number' => $ipInfo['as'] ?? null,
                'user_latitude' => $ipInfo['lat'] ?? null,
                'user_longitude' => $ipInfo['lon'] ?? null,
                'region_name' => $ipInfo['region_name'] ?? null,

                # Tracking Logic Keys
                'reference_id' => $payload['reference_id'] ?? $metadata['reference'] ?? null,
                'widget_id' => $payload['widget_id'] ?? null,
                'verification_mode' => $payload['verification_mode'] ?? null,
                'aml_status' => (bool)($payload['aml']['status'] ?? false),
            ];

            # Filter to prevent incoming blank payload parameters from wiping out Tier 1/2 rows
            $filteredTier3Data = array_filter($tier3KycData, function ($value) {
                return $value !== null && $value !== '' && $value !== '-';
            });

            # Merge and Update the structural KYC records
            $existingKyc = Kyc::where('user_id', $user->id)->first();
            if ($existingKyc) {
                $existingKyc->update($filteredTier3Data);
            } else {
                Kyc::create(array_merge($filteredTier3Data, ['user_id' => $user->id]));
            }

            # Upgrade User Model Levels
            $user->update([
                'account_level' => 'tier_3',
                'kyc_status' => $normalizedStatus === 'approved' ? 'verified' : 'pending',
            ]);

            # Handle explicit status-driven execution block for wallet locks
            if ($user->wallet && $normalizedStatus === 'approved') {
                $user->wallet->update([
                    'has_exceeded_limit' => false,
                    'status' => 'active'
                ]);
            }

            # Dispatch Notifications if fully approved
            if ($normalizedStatus === 'approved') {
                try {
                    KycLogger::log("Attempting to send Tier 3 Verification Notification", ['user' => $user->email]);
                    $user->notify(new TierThreeUpgradeNotifcation($user));
                    KycLogger::log("Tier 3 Verification Notification dispatched successfully", ['user' => $user->email]);
                } catch (\Throwable $e) {
                    KycLogger::error("Failed to send Tier 3 Upgrade Notification", [
                        'user' => $user->email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return response('Tier 3 processed', 200);

        } catch (\Exception $e) {
            KycLogger::log('Tier 3 Fail', ['err' => $e->getMessage()]);
            return response('Error', 500);
        }
    }


    public function processTierThreePassportVerification($payload)
    {
        try {
            $metadata = $payload['metadata'] ?? [];
            $data = $payload['data'] ?? [];
            $idData = $data['id']['data']['id_data'] ?? [];
            $selfieData = $data['selfie']['data'] ?? [];
            $ipInfo = $metadata['ipinfo'] ?? [];

            $user = User::where('id', $metadata['user_id'])->orWhere('email', $metadata['email'])->first();
            if (!$user) return response('User not found', 200);

            $verificationStatus = $payload['verification_status'] ?? null;
            $normalizedStatus = ($verificationStatus === 'Completed') ? 'approved' : 'pending';

            # Handle Additional Documents (Utility Bill/Address Proof)
            $additionalDocUrl = null;
            if (!empty($data['additional_document']) && isset($data['additional_document'][0]['document_url'])) {
                $additionalDocUrl = $this->converter->saveImageFromUrl($data['additional_document'][0]['document_url']);
            }

            # Prepare Tier 3 KYC data
            $tier3KycData = [
                'tier' => 'tier_3',
                'status' => $normalizedStatus,
                'webhook' => $payload,

                # Document Data
                'document_type' => $idData['document_type'] ?? null,
                'document_number' => $idData['document_number'] ?? $payload['verification_value'],
                'date_issued' => $idData['date_issued'] ?? null,
                'expiry_date' => $idData['expiry_date'] ?? null,
                'middle_name' => $idData['middle_name'] ?? null,
                'nationality' => $idData['nationality'] ?? null,
//                'dob' => $idData['date_of_birth'] ?? null,
                'utility_bill' => $additionalDocUrl,

                # Identity Scores
                'liveness_score' => $selfieData['liveness_score'] ?? null,
                'match_score' => $selfieData['match_score'] ?? null,

                # Image Conversions
                'id_image_url' => isset($payload['id_url']) ? $this->converter->saveImageFromUrl($payload['id_url']) : null,
                'id_back_url' => isset($payload['back_url']) ? $this->converter->saveImageFromUrl($payload['back_url']) : null,
                'selfie_image' => isset($payload['selfie_url']) ? $this->converter->saveImageFromUrl($payload['selfie_url']) : null,
                'additional_doc_url' => $additionalDocUrl,
                'verification_image' => $payload['verification_url'] ?? null,

                # Location & Network (Tier 3 must be very strict)
                'ip_address' => $ipInfo['query'] ?? null,
                'isp' => $ipInfo['isp'] ?? null,
                'timezone' => $ipInfo['timezone'] ?? null,
                'as_number' => $ipInfo['as'] ?? null,
                'user_latitude' => $ipInfo['lat'] ?? null,
                'user_longitude' => $ipInfo['lon'] ?? null,
                'region_name' => $ipInfo['region_name'] ?? null,

                # Logic
                'reference_id' => $payload['reference_id'] ?? null,
                'widget_id' => $payload['widget_id'] ?? null,
                'verification_mode' => $payload['verification_mode'] ?? null,
                'aml_status' => (bool)($payload['aml']['status'] ?? false),
            ];

            #  prevents null keys from wiping out existing Tier 2 records.
            $filteredTier3Data = array_filter($tier3KycData, function ($value) {
                return $value !== null && $value !== ''  && $value !== '-';
            });

            # Merge and Update
            $existingKyc = Kyc::where('user_id', $user->id)->first();
            if ($existingKyc) {
                $existingKyc->update($filteredTier3Data);
            } else {
                Kyc::create(array_merge($filteredTier3Data, ['user_id' => $user->id]));
            }

            # Upgrade User
            $user->update([
                'account_level' => 'tier_3',
                'kyc_status' => $normalizedStatus === 'approved' ? 'verified' : 'pending',
            ]);

            # Unlock Wallet if necessary
            if ($user->wallet && $normalizedStatus === 'approved') {
                $user->wallet->update(['has_exceeded_limit' => false, 'status' => 'active']);
            }

            if ($normalizedStatus === 'approved') {
                try {
                    KycLogger::log("Attempting to send Tier 3 Verification Notification", ['user' => $user->email]);
                    $user->notify(new TierThreeUpgradeNotifcation($user));
                    KycLogger::log("Tier 3 Verification Notification dispatched successfully", ['user' => $user->email]);
                 } catch (\Throwable $e) {
                      KycLogger::error("Failed to send Tier 3 Upgrade Notification", [
                        'user' => $user->email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return response('Tier 3 processed', 200);

        } catch (\Exception $e) {
            KycLogger::log('Tier 3 Fail', ['err' => $e->getMessage()]);
            return response('Error', 500);
        }
    }



    public function track(string $activity, string $description = null, array $properties = [])
    {
        UserActivityLog::create([
            'user_id' => Auth::id() ?? $properties['user_id'] ?? null,
            'activity' => $activity,
            'description' => $description ?: $this->getDefaultDescription($activity),
            'page_url' => request()->fullUrl(), #  Use request() helper instead
            'properties' => $properties,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent()  ?? "null"#  Use
        ]);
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

         $user->notify(new KycAbandonedNotification($user, $normalizedTier, $normalizedTier, $reason));

        KycLogger::log("KYC verification abandoned", [
            'user_id' => $user->email,
            'status'  => $status,
            'tier' => $normalizedTier,
            'reference_id' => $payload['reference_id'] ?? null,
            'message' => $reason,
        ]);

        return response('KYC abandoned, user can retry', 200);
    }


}
