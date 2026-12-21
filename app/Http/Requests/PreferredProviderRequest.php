<?php
namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PreferredProviderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'preferred_provider' => [
                'nullable',
                'required_without:preferred_betting_provider',
                'string',
                'in:paystack,nomba,9psb,safehaven,korapay',
            ],
            'preferred_betting_provider' => [
                'nullable',
                'required_without:preferred_provider',
                'string',
                'in:ncwallet,redbiller,9psb',
            ],
        ];
    }
}
