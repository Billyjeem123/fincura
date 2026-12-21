<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use App\Models\CryptoProvider;


class SellCryptoRequest extends FormRequest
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
            'provider_id' => 'required|exists:crypto_providers,id',
            'amount'      => 'required|numeric|min:1', // Amount in USD
            'proof'       => 'required',
            'hash'        => 'nullable|string|max:255',
        ];
    }




    public function withValidator(Validator $validator)
    {
        $validator->after(function ($validator) {
            $providerId = $this->input('provider_id');
            $amount = $this->input('amount');

            if ($providerId && $amount) {
                $provider = CryptoProvider::find($providerId);

                if ($provider && $amount < $provider->minimum_amount) {
                    $validator->errors()->add(
                        'amount',
                        "The minimum amount for {$provider->name} is {$provider->minimum_amount} USD."
                    );
                }
            }
        });
    }
}
