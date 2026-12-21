<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class GlobalRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules()
    {
        $rules = [];

        switch ($this->route()->getActionMethod()) {

            case "Register":
                $rules = [
                    'first_name' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z]+$/u'],
                    'last_name'  => ['required', 'string', 'max:255', 'regex:/^[A-Za-z]+$/u'],

                    'phone_number' => 'required|unique:users,phone',
                    'email' => 'required|email|unique:users,email',
                    'password' => 'required',
//                    'password'        => [
//                        'required',
//                        'string',
//                        'bail',
//                        'max:128',
//                        Password::min(8)
//                            ->letters()
//                            ->mixedCase()
//                            ->numbers()
//                            ->symbols()
//                    ],
                    'username' => 'required|unique:users,username',
                    'transaction_pin' => 'required|digits:4',
                    'device_token' => 'nullable',
                    'referral_code' => 'nullable|string',
                    'device_type' => 'required|string|in:android,ios,web',
                    "device_id" => 'required'
                ];
                break;

            case "chat":
                $rules = [
                    'message' => 'required|string|max:1000',
                    'image' => 'nullable|image|max:10240',
                    'image_url' => 'nullable|url',
                    'context' => 'nullable|array',
                ];
                break;

            case "validateToken":
                $rules = [
                    'email' => 'required|email|exists:users,email',
                    'token' => 'required|string|min:4',
                ];
                break;

            case "resetPasswordGuest":
                $rules = [
                    'email' => 'required|email|exists:users,email',
                    'token' => 'required|string|min:4',
                    'new_password' => 'required|string',
                ];
                break;


            case "requestDeletion":
                $rules = [
                    'virtual_card_id' => 'required',
                    'reason' => 'nullable',
                ];
                break;

            case "verifyBvn":
                $rules = [
                    'bvn' => 'required|digits:11',
                    'selfie_image' => 'required|string', // Base64
                    'address' => 'required|string',
                    'zipcode' => 'required|string',
                ];
                break;


            case "verifyTransaction":
            case "withdrawalStatus":
                $rules = [
                    'reference' => 'required',
                ];
                break;


            case "getCost":
                $rules = [
                    'numbers' => 'required|array',
                ];
                break;

            case "fundBettingAccount":
                $rules = [
                    'product' => 'required|string',
                    'customer_id' => 'required|string',
                    'amount' => 'required|numeric|min:100',
                    'phone_no' => 'required|string',
                    "transaction_pin" => 'required'
                ];
                break;


            case "sendAnnouncement":
                $rules = [
                    'message.required' => ' message is required.',
                ];
                break;


            case "createCard":
                $rules = [
                    'amount' => 'required|numeric',
                    'wallet_debit_type' => 'required|string',
                ];
                break;

            case "updateCardDetails":
                $rules = [
                    'customerId' => ['required', 'string'],
                    'firstName' => ['sometimes', 'string', 'max:100'],
                    'lastName' => ['sometimes', 'string', 'max:100'],
                    'idImage' => ['nullable', 'string'], // could be base64 or a file URL
                    'userPhoto' => ['nullable', 'string'], // could be base64 or a file URL
                    'phoneNumber' => ['sometimes', 'string', 'max:20'],
                    'country' => ['sometimes', 'string', 'max:100'],
                    'city' => ['sometimes', 'string', 'max:100'],
                    'state' => ['sometimes', 'string', 'max:100'],
                    'zipCode' => ['nullable', 'string', 'max:20'],
                    'line1' => ['sometimes', 'string', 'max:150'],
                    'houseNumber' => ['nullable', 'string', 'max:50'],
                ];
                break;


            case "LoginWithPin":
                $rules = [
                    'pin' => 'required|digits:4',
                    "email" => "required|email",
                    "device_token" => "required",
                ];
                break;


            case "createEsim":
                $rules = [
                    'productId' => 'required|string',
                    'iso3' => 'required|string|size:3',
                    "platform_markup" => 'nullable',
                    'provider_cost' => 'nullable',
                    "total_cost" => 'nullable'
                ];
                break;


            case "saveServiceCharges":
                $rules = [
                    'services' => 'required|array|min:1',
                    'services.*.type' => 'required|string',
                    'services.*.rate' => 'required|numeric|min:1',
                    '_token' => 'nullable'
                ];
                break;


            case "subscribeToDojah":
                $rules = [
                    'webhook' => 'required|url',
                    'service' => 'required|string'
                ];
                break;


            case "sendSMS":
                $rules = [
                    'transaction_pin' => 'required|string',
                    "campaign_name" => 'required|string',
                    'numbers' => 'required|array|min:1',
                    'message' => 'required|string',
                    'sender_id' => 'required|string',
                    'cost' => 'required'
                ];
                break;


            case "updateProfileImage":
                $rules = [
                    'image' => 'required',
                ];
                break;


            case "getServiceCharge":
                $rules = [
                    'service' => 'required',
                ];
                break;

            case "buy_international_airtime":
                $rules = [
                    'country_code' => 'required',
                    'operator_id' => 'required',
                    'product_type_id' => 'required',
                    'variation_code' => 'required',
                    'amount' => 'required|numeric|min:0',
                    'phone_number' => 'required',
                    "transaction_pin" => "required|string"
                ];
                break;


            case "verifyNin":
                $rules = [
                    'nin' => 'required|digits:11',
                    'selfie_image' => 'required|string',
                    'first_name' => 'nullable|string|max:255',
                    'last_name' => 'nullable|string|max:255',
                    'address' => 'required|string',
                    'zipcode' => 'required|string'
                ];
                break;


            case "initiateTransfer":
                $rules = [
                    'amount' => 'required|numeric|min:100',
                    'bankCode' => 'required',
                    'is_beneficiary' => ['boolean'],
                    'bankName' => 'required',
                    'accountNumber' => 'required|numeric'
                ];
                break;


            case "saveToken":
                $rules = [
                    'device_token' => 'required'
                ];
                break;


            case "getDataPlans":
                $rules = [
                    'country' => 'nullable|string',
                    'type' => 'nullable|string|in:LOCAL,REGION'
                ];
                break;


            case "WithdrawFromCard":
                $rules = [
                    'card_id' => 'required',
                    'amount' => 'required',
                    'withdrawal_type' => 'required|in:NGN,USD',
                    "transaction_pin" => "required"
                ];
                break;


            case 'documentUploads':
                $rules = [
                    'image' => 'required|file|mimes:jpeg,png,jpg,gif,webp,pdf',
                ];
                break;


            case "saveDollarRate":
                $rules = [
                    'dollar_rate' => 'required',
                    '_token' => 'nullable'
                ];
                break;

            case "calculateFee":
                $rules = [
                    'amount' => 'required|numeric|min:1',
                    'provider' => 'required|string',
                    'type' => 'required|string|in:deposit,transfer,withdrawal'
                ];
                break;


            case "updateTransactionPin":
                $rules = [
                    'current_pin' => ['required', 'digits:4'],
                    'new_pin' => ['required', 'digits:4', 'different:current_pin'],
                ];
                break;

            case "verifyBettingID":
                $rules = [
                    'betting_number' => 'required|string',
                    'betsite_id' => 'required|integer',
                ];
                break;


            case "verifyDriverLicense":
                $rules = [
                    'license_number' => 'required',
                ];
                break;

            case "createVirtualCard":
                $rules = [
                    'title' => 'required|string|max:255',
                    'color' => 'required|string|max:50',
                    'amount' => 'required|numeric|min:0.01',
                    'userId' => 'required|exists:virtual_cards,eversend_user_id',
                    'currency' => 'required|string|in:USD,EUR,NGN,USG',
                    'brand' => 'required|string|in:visa,mastercard',
                ];
                break;


            case "fundBettingWallet":
                $rules = [
                    'amount' => 'required|numeric|min:100',
                    'betting_number' => 'required|string',
                    'betsite_id' => 'required|integer',
                ];
                break;


            case "FundWallet":
            case "Withdrawal":
                $rules = [
                    'amount' => 'required|numeric',
                    'card_id' => 'required',
                    'currency' => 'nullable',
                    'funding_type' => 'required|in:NGN,USD',
                    "transaction_pin" => 'required'
                ];
                break;


            case "myTransactionHistory":
            case "sendTransactionHistoryPdf":
                $rules = [
                    'start_date' => ['nullable', 'date'],
                    'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
                    'service_type' => ['nullable', 'string'],
                    'amount' => ['nullable', 'numeric'],
                    'status' => ['nullable', 'string'],
                    'page' => ['nullable', 'integer', 'min:1'],
                    'per_page' => ['nullable', 'integer', 'min:1'],
                ];
                break;


            case "buy_broadband_spectranent":
                $rules = [
                    'variation_code' => 'required|string',
                    'amount' => 'required|numeric|min:1',
                    'quantity' => 'required|integer|min:1',
                    'phone_number' => 'required|string',
                    "transaction_pin" => "required"
                ];
                break;

            case "transferToBank":
                $rules = [
                    'amount' => 'required|numeric|min:100',
                    'account_number' => 'required|string|digits:10',
                    'bank_code' => 'required|string',
                    'account_name' => 'required|string|max:255',
                    'bank_name' => 'sometimes|string|max:255',
                    'narration' => 'required|string|max:255',
                    'transaction_pin' => 'required|string|digits:4',
                ];
                break;


            case "resolveAccount":
                $rules = [
                    'account_number' => 'required|string|digits:10',
                    'bank_code' => 'required|string',
                ];
                break;

            case "buy_broadband_smile":
                $rules = [
                    'variation_code' => 'required|string',
                    'amount' => 'required|numeric|min:1',
                    'account_id' => 'required|string',
                    'phone_number' => 'required|string',
                    "transaction_pin" => "required"
                ];
                break;


            case "buy_giftcard":
                $rules = [
                    'product_id' => 'required|string',
                    'amount' => 'required|numeric|min:1',
                    'recipient_email' => 'required|email',
                    'recipient_country_code' => 'required|string',
                    'quantity' => 'required|integer|min:1',
                    'recipient_phone' => 'required|string',
                    "transaction_pin" => "required"
                ];
                break;


            case "resendEmailOTP":
                $rules = [
                    'email' => 'required|email|exists:users,email',
                ];
                break;

            case "initializeTransaction":
                $rules = [
                    'amount' => 'required|numeric|min:1',
                ];
                break;


            case 'updatePassword':
                $rules = [
                    'old_password' => [
                        'required',
                        function ($attribute, $value, $fail) {
                            if (!Hash::check($value, auth()->user()->password)) {
                                $fail('The old password is incorrect.');
                            }
                        },
                    ],
                    'new_password' => 'required|confirmed|different:old_password',
                    'new_password_confirmation' => 'required', #  Confirm password must match new_password
                ];
                break;


            case "buy_waec_direct":
                $rules = [
                    'waec_type' => 'required|string',
                    'quantity' => 'required|integer|min:1',
                    'variation_code' => 'required|string',
                    'amount' => 'required|numeric|min:0',
                    'phone_number' => 'required|string',
                    "transaction_pin" => "required"
                ];
                break;

            case "Login":
                $rules = [
                    'email_or_username' => 'required|string', // ✅ supports both email and username
                    'password' => 'required|string',
                    "device_id" => 'required|string',
                ];
                break;

            case "confirmEmailOtp":
                $rules = [
                    'email' => 'required|string',
                    'otp' => 'required',
                ];
                break;

            case "checkCredential":
                $rules = [
                    'email' => 'nullable|email',
                    'username' => 'nullable|string|max:255',
                    'phone_number' => 'nullable|string|max:15',
                ];
                break;


            case "buyAirtime":
                $rules = [
                    'product_code' => 'required|string|max:100',
                    'amount' => 'required|numeric|min:50',
                    'phone_number' => 'required|digits_between:10,15',
                    "transaction_pin" => "required"
                ];
                break;

            case "buyData":
                $rules = [
                    'product_code' => "required",
                    'amount' => "required",
                    'phone_number' => "required",
                    'variation_code' => "required",
                    "transaction_pin" => "required"
                ];
                break;


            case "FreezeACard":
            case "terminateACard":
            case "UnFreezeACard":
            case "freezeUnFreezeCard":
                $rules = [
                    'card_id' => "required",
                    'action' => 'nullable|in:freeze,unfreeze'
                ];
                break;


            case "createBeneficiary":
                $rules = [
                    'phone' => 'nullable|string',
                    'service_type' => 'required|string',
                    'name' => 'nullable|string',
                    "data" => 'required'
                ];
                break;

            case "deleteBeneficiary":
                $rules = [
                    'id' => 'required|exists:beneficiaries,id',

                ];
                break;

            case "buy_cable":
                $rules = [
                    'cable_type' => 'required|string',
                    'smartcard' => 'required|string',
                    'variation_code' => 'required|string',
                    'amount' => 'required|numeric|min:0',
                    'phone_number' => 'required|string',
                    "transaction_pin" => "required"
                ];
                break;


            case "buy_electricity":
                $rules = [
                    'electricity_type' => 'required|string',
                    'meter_number' => 'required|string',
                    'variation_code' => 'required|string',
                    'amount' => 'required|numeric|min:0',
                    'phone_number' => 'required|string',
                    "transaction_pin" => "required",
                ];
                break;


            case "verify_jamb":
                $rules = [
                    'type' => 'required|string',
                    'jamb_id' => 'required|string',
                    'variation_code' => 'required|string',
                ];
                break;


            case "buy_jamb":
                $rules = [
                    'jamb_type' => 'required|string',
                    'jamb_id' => 'required|string',
                    'variation_code' => 'required|string',
                    'amount' => 'required|numeric|min:0',
                    'phone_number' => 'required|string',
                    "transaction_pin" => "required",
                ];
                break;

            case 'forgetPassword':
            case "resetPin":
                $rules = [
                    'email' => 'required',

                ];
                break;


            case "requestDeletion":
                $rules = [
                    'reason' => 'required',

                ];
                break;

            case "inAppTransfer":
            case "InAppTransferNow":
                $rules = [
                    'identifier' => 'required|string',
                    'amount' => 'required|numeric',
                    "transaction_pin" => 'required'
                ];

                break;

            default:
                break;
        }
        return $this->handleUnwantedParams($rules);
    }


    public function messages()
    {
        $messages = [];

        switch ($this->route()->getActionMethod()) {
            case 'Register':
                $messages = [
                    'first_name.required' => 'First name is required.',
                    'first_name.regex' => 'First name can only contain letters.',
                    'last_name.regex' => 'Last name can only contain letters.',
                    'last_name.required' => 'Last name is required.',
                    'phone_number.required' => 'Phone number is required.',
                    'phone_number.unique' => 'This phone number is already taken.',
                    'phone_number.regex' => 'Phone number must be 10 to 15 digits.',
                    'email.required' => 'Email is required.',
                    'email.unique' => 'This email is already taken.',
                    'username.required' => 'Username is required.',
                    'email.email' => 'Provide a valid email address.',
                    'password.required' => 'Password is required.',
//                    'password.min' => 'Password must be at least 8 characters.',
//                    'password.max' => 'Password cannot exceed 128 characters.',
//                    'password.mixed' => 'Password must contain at least one uppercase and one lowercase letter.',
//                    'password.letters' => 'Password must contain at least one letter.',
//                    'password.numbers' => 'Password must contain at least one number.',
//                    'password.symbols' => 'Password must contain at least one special character.',
//                    'password.uncompromised' => 'This password has appeared in a data leak. Please choose a different password.',
                    'transaction_pin.required' => 'Transaction PIN is required.',
                    'transaction_pin.digits' => 'Transaction PIN must be exactly 4 digits.',
                ];
                break;
        }

        return $messages;
    }


    /**
     * Private function to detect and handle extra parameters.
     *
     * @param array $rules
     * @return array
     */
    private function handleUnwantedParams(array $rules): array
    {
        $inputParams = array_keys($this->all());
        $allowedParams = array_keys($rules);
        $allowedExtraParams = [
            'per_page', 'charges', 'page', 'search', 'token',
            'image', 'transaction_pin', 'token' . '_token',
            'network', 'disco', 'description', 'narration'
        ];
        $extraParams = array_diff($inputParams, $allowedParams, $allowedExtraParams);
        if (!empty($extraParams)) {
            foreach ($extraParams as $extraParam) {
                $rules[$extraParam] = 'prohibited';
            }
        }

        return $rules;
    }
}
