<?php


namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserCryptoSettingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => 'crypto_settings',
            'id' => $this->id,
            'attributes' => [
                'settlement_destination' => $this->settlement_destination,
                'bank_code' => $this->bank_code,
                'bank_name' => $this->bank_name,
                'account_number' => $this->account_number,
                'account_name' => $this->account_name,
            ]
        ];
    }
}
