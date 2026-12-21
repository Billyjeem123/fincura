<?php

namespace App\Http\Controllers\v1\Auth;

use App\Helpers\PaymentLogger;
use App\Helpers\UsdtLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Http\Resources\UserResource;
use App\Models\Announcement;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\ActivityTracker;
use App\Services\StroUsdtService;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class UserController extends Controller
{

    private UserService $userService;
    public  $tracker;

    public function __construct(UserService $userService, ActivityTracker $activityTracker){

         $this->userService = $userService;
         $this->tracker = $activityTracker;


    }
    public function Register(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();

            if (!empty($validatedData['device_id']) && $this->isDeviceInUse($validatedData['device_id'])) {
                return Utility::outputData(true, 'This device is already registered to another account', [], 200);
            }

            $user = $this->userService->processOnboarding($validatedData);

            return Utility::outputData(true, 'User registered successfully', $user, 201);
        } catch (\Exception $e) {
            Log::error("Error during user registration: " . $e->getMessage());

            return Utility::outputData(false, $e->getMessage(), [Utility::getExceptionDetails($e)], 500);
        }
    }


    public function Login(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $user = $this->userService->authenticateUser($validatedData);

            if ($user instanceof JsonResponse) {
                return $user;
            }

            $userId = $user['user']['id'] ?? null;

            $this->tracker->track('login', null, [
                'user_id' => $userId,
                'logged in' => true,
            ]);
            try {
                $walletResponse = app(StroUsdtService::class)->createUsdtAddress($userId);
                $user['usdt_wallet'] = $walletResponse['data'] ?? null;
            } catch (\Throwable $ex) {
                UsdtLogger::log("USDT Wallet creation failed for user {$userId}: " . $ex->getMessage());
                $user['usdt_wallet'] = null;
            }

            return Utility::outputData(true, 'Login successful', $user, 200);

        } catch (\Throwable $e) {
            Log::error("Error during login: " . $e->getMessage());
            return Utility::outputData(
                false,
                "Unable to login. Please check your credentials",
                [Utility::getExceptionDetails($e)],
                401
            );
        }
    }



    public function checkCredential(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $response = $this->userService->verifyCredential($validatedData);

            if ($response instanceof JsonResponse) {
                return $response;
            }

            return Utility::outputData(true, 'Credential check complete', $response, 200);
        } catch (\Throwable $e) {
            Log::error('Credential check failed: ' . $e->getMessage());
            return Utility::outputData(false, 'Unable to check credential', [], 500);
        }
    }


    public function allUsers(GlobalRequest $request)
    {
        try {
            $search = $request->input('search');
            $users = $this->userService->fetchAllUsers($search);

            return Utility::outputData(true, 'Users fetched successfully', $users, 200);

        } catch (\Throwable $e) {
            Log::error('Fetching users failed: ' . $e->getMessage());
            return Utility::outputData(false, 'Unable to fetch users', [Utility::getExceptionDetails($e)], 500);
        }
    }


    public function resendEmailOtp(GlobalRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $response = $this->userService->resendEmailOtp($validated);

            if ($response instanceof JsonResponse) {
                return $response;
            }

            return Utility::outputData(true, 'OTP sent to your email address.', [], 200);

        } catch (\Throwable $e) {
            Log::error("Resend OTP error: " . $e->getMessage());
            return Utility::outputData(false, 'Something went wrong while sending OTP.', [], 500);
        }
    }



    public function confirmEmailOtp(GlobalRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $response = $this->userService->verifyEmailOtp($validated);

            if ($response instanceof JsonResponse) {
                return $response;
            }

            return Utility::outputData(true, 'You have successfully verified your account.', $response, 200);
        } catch (\Throwable $e) {
            Log::error("Email OTP verification failed: " . $e->getMessage());
            return Utility::outputData(false, 'An error occurred. Please try again.', [], 500);
        }
    }


    public function isDeviceInUse($deviceId): bool
    {

        return UserDevice::where('device_id', $deviceId)
            ->where('is_active', true)
            ->exists();
    }




    public function updatePassword(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $data =  $this->userService->processPasswordUpdate($validatedData);
            $this->tracker->track('change_password',  null, [
                'effective' => true,
            ]);
            return  Utility::outputData(true, "Password updated successfully", $data, 200);
        } catch (Throwable $e) {
            return Utility::outputData(false, "Unable to process request, Please try again later", Utility::getExceptionDetails($e), 500);
        }
    }

    public function forgetPassword(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $result = $this->userService->forgetPassword($validatedData);
            return Utility::outputData($result['success'], $result['message'], ($result['data']), 200);
        } catch (\Exception $e) {
            Log::error('Unable to process', (array)$e->getMessage());
            return Utility::outputData(false, 'Unable to process request, Please try again later.', [], 422);
        }
    }


    public function validateToken(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $result = $this->userService->validateResetToken($validatedData);

            return Utility::outputData($result['success'], $result['message'], $result['data'], $result['status']);
        } catch (\Exception $e) {
            Log::error('Token Validation Error: ' . $e->getMessage());
            return Utility::outputData(false, 'Unable to validate code, please try again later.', [], 422);
        }
    }


    public function resetPasswordGuest(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();

            $result = $this->userService->processGuestPasswordReset($validatedData);

            return Utility::outputData(
                $result['success'],
                $result['message'],
                $result['data'],
                $result['status']
            );
        } catch (Throwable $e) {
            Log::error('Guest Password Reset Error: ' . $e->getMessage());
            return Utility::outputData(false, "Unable to process request", [], 500);
        }
    }

    public function resetPin(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $result = $this->userService->resetPin($validatedData);
            return Utility::outputData($result['success'], $result['message'], ($result['data']), 200);
        } catch (\Exception $e) {
            return Utility::outputData(false, 'Unable to process request, Please try again later.', [], 422);
        }
    }

    public function updateTransactionPin(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();

            $data = $this->userService->processTransactionPinUpdate($validatedData);
            if($data instanceof JsonResponse){
                return $data;
            }

            $this->tracker->track('change_translation_pin',  null, [
                'effective' => true,
            ]);
            return Utility::outputData(true, "Transaction PIN updated successfully", $data, 200);
        } catch (Throwable $e) {
            return Utility::outputData(false, "Unable to process request. Please try again later", Utility::getExceptionDetails($e), 500);
        }
    }

    public function saveToken(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $result = $this->userService->processSavingToken($validatedData);
            return Utility::outputData($result['success'], $result['message'], $result['data'], $result['status']);
        } catch (\Exception $e) {
            return Utility::outputData(false, 'Unable to process request, please try again later.', [], 500);
        }
    }


    public function Logout(GlobalRequest $request): JsonResponse
    {
        try {
            $user = Auth::user();
            $result = $this->userService->processLogout($user);
            $this->tracker->track('logout',  null, [
                "effective" => true,
            ]);

            return Utility::outputData($result['success'], $result['message'], $result['data'], $result['status']);
        } catch (\Exception $e) {
            return Utility::outputData(false, 'Unable to logout. Please try again later.', [], 500);
        }
    }


    public function LoginWithPin(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $result = $this->userService->processPinLoginToken($validatedData);
            return Utility::outputData($result['success'], $result['message'], $result['data'], $result['status']);
        } catch (\Exception $e) {
            Log::error('Pin login failed: ' . $e->getMessage());
            return Utility::outputData(false, 'Unable to process request, please try again later.', [], 500);
        }
    }


    public function allAnnouncement(GlobalRequest $request): JsonResponse
    {
        try {
            $announcements = Announcement::all()->select('message', 'title');
            return Utility::outputData(true, 'Announcements fetched successfully.', $announcements, 200);

        } catch (\Throwable $e) {
            Log::error('Failed to fetch announcements: ' . $e->getMessage());

            return Utility::outputData(false, 'Unable to fetch announcements.', [Utility::getExceptionDetails($e)], 500);
        }
    }


    public static function generateReferralCodesForAllUsers(): void
    {
        // Fetch all users without a referral code
        $users = User::get();

        foreach ($users as $user) {
            $prefix = strtoupper($user->first_name);

            // Generate unique code
            do {
                $code = $prefix . rand(1000, 9999);
            } while (User::where('referral_code', $code)->exists());

            // Save generated code
            $user->referral_code = $code;
            $user->save();
        }
    }

    public function search(Request $request): JsonResponse
    {
        $query = User::query()->select('id', 'first_name', 'last_name', 'email', 'image', 'phone', 'username');

        if ($request->filled('email')) {
            $query->where('email', 'LIKE', '%' . $request->email . '%');
        }

        if ($request->filled('phone_number')) {
            $query->where('phone', 'LIKE', '%' . $request->phone_number . '%');
        }


        $user = $query->first();

        if (!$user) {
            return response()->json([
                'message' => 'User not found'
            ], 404);
        }

        return response()->json([
            'data' => [
                'type' => 'User',
                'id' => $user->id,
                'attributes' => [
                    'first_name' => $user->first_name,
                    'maiden_name' => $user->maiden_name,
                    'last_name' => $user->last_name,
                    'phone_number' => $user->phone,
                    'username' =>$user->username,
                    'image' => $user->image,
                    'email' => $user->email,
                ]
            ]
        ]);
    }




}
