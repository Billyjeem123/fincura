<?php


namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SafeHavenSubAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phoneNumber' => ['required', 'string'],
            'emailAddress' => ['required', 'email'],
            'externalReference' => ['required', 'string', 'max:100'],

            'identityType' => [
                'required',
                'string',
                'in:NIN,vNIN,BVN,BVNUSSD,vID'
            ],

            // Required for BVN, NIN, BVNUSSD
            'identityNumber' => [
                'required_if:identityType,BVN,NIN,BVNUSSD',
                'nullable',
                'string'
            ],

            // Required for vID, BVN, NIN
            'identityId' => [
                'required_if:identityType,vID,BVN,NIN',
                'nullable',
                'string'
            ],

            // OTP for BVN, NIN, BVNUSSD
            'otp' => [
                'required_if:identityType,BVN,NIN,BVNUSSD',
                'nullable',
                'string'
            ],

            'callbackUrl' => ['nullable', 'url'],

            'autoSweep' => ['nullable', 'boolean'],

            'autoSweepDetails' => ['nullable', 'array'],
        ];
    }

    public function messages(): array
    {
        return [
            'identityNumber.required_if' => 'Identity number is required for the selected identity type.',
            'identityId.required_if' => 'Identity ID is required for the selected identity type.',
            'otp.required_if' => 'OTP is required to complete verification.',
        ];
    }
}
