<?php

namespace App\Http\Resources;

use App\Models\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => 'User',
            'id' => $this->resource->id,
            'attributes' => [
                # User-related fields
                'first_name' => $this->first_name ?? null,
                'maiden_name' => $this->maiden_name ?? null,
                'last_name' => $this->last_name ?? null,
                'image' => $this->image ?? null,

                'email' => $this->email ?? null,
                'phone' => $this->phone ?? null,
                'username' => $this->username ?? null,
                'kyc_status' => $this->kyc_status,
                'kyc_type' => $this->kyc_type,
                'is_account_verified' => (bool)($this->email_verified_at ?? false),
                'has_virtual_card' => $this->virtual_card !== null,
             //   'virtual_card_ids' => $this->whenLoaded('virtual_cards', fn() => $this->virtual_cards),
                //   'virtual_card' => $this->whenLoaded('virtual_cards', fn () => $this->virtual_cards ?? null),
                'account_level' => $this->account_level ?? null,
                'account_info' => $this->whenLoaded('wallet', function () {
                    return [
                        'balance' => $this->wallet->amount ?? null,
                        'has_exceeded_limit' => (bool)($this->wallet->has_exceeded_limit ?? false),

                    ];
                }),

                'usdt_wallet' => $this->whenLoaded('usdtWallet', function () {
                    return new UsdtWalletDetailsResource($this->usdtWallet);
                }),

                'account_details' => $this->whenLoaded('virtual_accounts', function () {
                    return AccountDetailsResource::collection($this->virtual_accounts);
                }),
                'has_esim' => $this->esim()->exists(),
                'has_virtual_wallet' => $this->virtual_accounts()->exists(),
                'referral_code' => $this->referral_code,
                'referral_count' => $this->referrals_count ?? 0,
                'referral' => $this->referralDetails(),
                'has_linked_external_wallet' => $this->cryptoSetting !== null,
                'created_at' => optional($this->created_at)->format('M d, Y'),
            ]
        ];
    }

    public function referralDetails(): array
    {
        $referralFee = Settings::get('referral_fee');
        $referralMinimumDepositAmount = Settings::get('referral_minimum_deposit_amount');

        return [
            'referral_fee' => $referralFee,
            'referral_minimum_deposit_amount' => $referralMinimumDepositAmount,
        ];
    }

}
