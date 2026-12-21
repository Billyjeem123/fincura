<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SafeHavenOTPRequest extends FormRequest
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
    public function rules(): array
    {
        return [
            'otp' => 'sometimes',
            'identity_id' => 'required|string',
            'verification_type' => 'required|in:BVN,NIN',
            'verification_number' => 'nullable|string',
            'dob' => 'sometimes|date_format:Y-m-d',
            'phone_number' => 'sometimes'
        ];
    }
}
