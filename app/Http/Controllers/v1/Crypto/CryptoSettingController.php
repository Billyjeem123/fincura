<?php

namespace App\Http\Controllers\v1\Crypto;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateCryptoSettingsRequest;
use App\Http\Resources\UserCryptoSettingResource;
use App\Services\CryptoSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class CryptoSettingController extends Controller
{
    public function __construct(
        private readonly CryptoSettingService $settingService
    ) {}

    /**
     * Fetch authenticated user's crypto settlement settings.
     */

    public function show(): JsonResponse
    {
        try {
            $user = Auth::user();
            $settings = $this->settingService->getUserSettings($user);

            if (!$settings) {
                return response()->json([
                    'status'  => true,
                    'message' => 'No crypto settings configured yet.',
                    'data'    => null,
                ], 200);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Crypto settings retrieved successfully.',
                'data'    => new UserCryptoSettingResource($settings),
            ], 200);

        } catch (\Throwable $e) {
            Log::error('Fetch Crypto Settings Error', [
                'user_id' => Auth::id(),
                'error'   => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to retrieve crypto settings.',
                'data'    => null,
            ], 500);
        }
    }
    /**
     * Update authenticated user's crypto settlement settings.
     */
    public function update(UpdateCryptoSettingsRequest $request): JsonResponse
    {
        try {
            $user = Auth::user();
            $settings = $this->settingService->updateUserSettings($user, $request->validated());

            return response()->json([
                'status'  => true,
                'message' => 'Crypto settlement settings updated successfully.',
                'data'    => new UserCryptoSettingResource($settings),
            ], 200);

        } catch (\Throwable $e) {
            Log::error('Update Crypto Settings Error', [
                'user_id' => Auth::id(),
                'error'   => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Failed to update crypto settings.',
                'data'    => null,
            ], 500);
        }
    }
}

