<?php


namespace App\Services;

use App\Helpers\Web3Logger;
use App\Models\User;
use App\Models\UserCryptoSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CryptoSettingService
{
    /**
     * Fetch or initialize crypto settings for a given user.
     */
    public function getUserSettings(User $user): ?UserCryptoSetting
    {
        return $user->cryptoSetting;
    }

    /**
     * Update or create crypto settlement settings for a user.
     */
    public function updateUserSettings(User $user, array $data): UserCryptoSetting
    {
        return DB::transaction(function () use ($user, $data) {
            $isExternal = ($data['settlement_destination'] ?? null) === 'external_bank';

            $setting = UserCryptoSetting::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'settlement_destination' => $data['settlement_destination'],
                    'bank_code'              => $isExternal ? ($data['bank_code'] ?? null) : null,
                    'bank_name'              => $isExternal ? ($data['bank_name'] ?? null) : null,
                    'account_number'         => $isExternal ? ($data['account_number'] ?? null) : null,
                    'account_name'           => $isExternal ? ($data['account_name'] ?? null) : null,
                ]
            );

            Log::info('User Crypto Settlement Settings Updated', [
                'user_id'                => $user->id,
                'settlement_destination' => $setting->settlement_destination,
                'bank_code'              => $setting->bank_code,
                'account_number'         => $setting->account_number,
            ]);

            return $setting;
        });
    }
}
