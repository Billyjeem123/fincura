<?php


namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCryptoSettingsRequest extends FormRequest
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
     */
    public function rules(): array
    {
        return [
            'settlement_destination' => [
                'required',
                'string',
                Rule::in(['in_app', 'external_bank']),
            ],
            'bank_code' => [
                'required_if:settlement_destination,external_bank',
                'nullable',
                'string',
                'max:20',
            ],
            'bank_name' => [
                'required_if:settlement_destination,external_bank',
                'nullable',
                'string',
                'max:100',
            ],
            'account_number' => [
                'required_if:settlement_destination,external_bank',
                'nullable',
                'string',
                'digits:10',
            ],
            'account_name' => [
                'required_if:settlement_destination,external_bank',
                'nullable',
                'string',
                'max:150',
            ],
        ];
    }

    /**
     * Custom validation error messages.
     */
    public function messages(): array
    {
        return [
            'settlement_destination.required' => 'Please select a settlement destination.',
            'settlement_destination.in' => 'Invalid settlement destination provided.',
            'bank_code.required_if' => 'Bank code is required when external bank payout is selected.',
            'bank_name.required_if' => 'Bank name is required when external bank payout is selected.',
            'account_number.required_if' => 'Account number is required when external bank payout is selected.',
            'account_number.digits' => 'Account number must be exactly 10 digits.',
            'account_name.required_if' => 'Account name is required when external bank payout is selected.',
        ];
    }
}
