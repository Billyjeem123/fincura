<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NinePsbTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Allow all authenticated users
    }

    public function rules(): array
    {
        return [
            'amount' => 'required|numeric|min:1',
            'account_number' => 'required|string',
            "account_name" => "required",
            'bank_code' => 'required|string',
            'narration' => 'nullable|string',
            'transaction_pin' => 'required',
            "image" => "nullable",
        ];
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'Amount is required',
            'account_number.required' => 'Account number is required',
            'bank_code.required' => 'Bank code is required',
            'transaction_pin.required' => 'Transaction PIN is required',
        ];
    }
}
