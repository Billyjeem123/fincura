<?php


namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCryptoProviderRequest extends FormRequest
{
    public function authorize()
    {
        return true; // Allow all authenticated users; adjust if needed
    }

    public function rules()
    {
        return [
            'name' => 'required|string',
            'wallet_address' => 'required|string',
            'rate' => 'required|numeric',
            'symbol' => 'required',
            'network' => 'required',
            'image' => 'required|image',
            'qr_code' => 'required|image',
            'minimum_amount' => 'required|numeric',
        ];
    }
}
