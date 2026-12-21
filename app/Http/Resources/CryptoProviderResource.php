<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class CryptoProviderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => 'CryptoProvider',
            'id' => $this->id,
            'attributes' => [
                'name' => $this->name,

                'image' => $this->image
                    ? url(Storage::url($this->image))
                    : null,

                'qr_code' => $this->qr_code
                    ? url(Storage::url($this->qr_code))
                    : null,

                'wallet_address' => $this->wallet_address,
                'symbol' => $this->symbol,
                'minimum_amount' => $this->minimum_amount,
                'network' => $this->network,
                'rate' => $this->rate,
            ]
        ];
    }
}
