<?php


namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCryptoProviderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // change if you add auth logic later
    }

    public function rules(): array
    {
        return [
            'name'           => 'required|string',
            'symbol'         => 'required|string',
            'network'        => 'required|string',
            'wallet_address' => 'required|string',
            'rate'           => 'required|numeric',
            'image'          => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'minimum_amount'  => 'required|numeric',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Provider name is required',
            'rate.numeric'  => 'Rate must be a number',
            'image.image'   => 'Uploaded file must be an image',
        ];
    }
}
