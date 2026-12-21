<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NinePsbResolveAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // allow authenticated users; modify if needed
    }

    public function rules(): array
    {
        return [
            'account_number' => 'required|string|size:10',
            'bank_code' => 'required|string|max:10',
        ];
    }

    public function messages(): array
    {
        return [
            'account_number.required' => 'Account number is required',
            'account_number.size' => 'Account number must be 10 digits',
            'bank_code.required' => 'Bank code is required',
        ];
    }
}
