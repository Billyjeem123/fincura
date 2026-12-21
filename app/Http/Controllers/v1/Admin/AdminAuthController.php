<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminLoginRequest;
use App\Http\Requests\GlobalRequest;
use App\Http\Requests\verify2FARequest;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AdminAuthController extends Controller
{

    public function LoginAdmin(AdminLoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();

        $admin = Admin::where('email', $credentials['email'])->first();

        if (!$admin || !Hash::check($credentials['password'], $admin->password) || !$admin->is_active) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid login credentials.',
            ], 401);
        }

        $confirmtwofactor = Settings::get('confirm_2_factor', 0);

        if ($confirmtwofactor) {

            $otp = random_int(100000, 999999);

            $admin->update([
                'two_factor_code' =>  ($otp),
                'two_factor_expires_at' => now()->addMinutes(5),
            ]);

            Mail::raw(
                "Your admin login verification code is: {$otp}. It expires in 5 minutes.",
                function ($message) use ($admin) {
                    $message->to($admin->email)
                        ->subject('Admin Login Verification');
                }
            );

            return response()->json([
                'status' => true,
                'message' => 'Verification code sent to your email.',
                'requires_2fa' => true,
                'redirect' => route('admin.otp'),
            ]);

        }

        $admin->update(['last_login_at' => now()]);

        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();

        AdminActivityLog::track("Login", "Logged in");

        return response()->json([
            'status' => true,
            'message' => 'Login successful.',
            'redirect' => route('admin.home'),
            'user' => [
                'id' => $admin->id,
                'name' => $admin->first_name . ' ' . $admin->last_name,
                'email' => $admin->email,
                'role' => $admin->role
            ],
        ]);
    }




    public function verify2FA(verify2FARequest $request): JsonResponse
    {
       $validated = $request->validated();

        $admin = Admin::where('email', $validated['email'])->first();

        if (
            !$admin ||
            empty($admin->two_factor_code) ||
            empty($admin->two_factor_expires_at) ||
            !hash_equals((string) $admin->two_factor_code, (string) $validated['code']) ||
            now()->gt($admin->two_factor_expires_at)
        ) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid or expired verification code.',
            ], 401);
        }

        // ✅ Clear OTP
        $admin->update([
            'two_factor_code' => null,
            'two_factor_expires_at' => null,
            'last_login_at' => now(),
        ]);

        // ✅ NOW login
        Auth::guard('admin')->login($admin); // no remember

        $request->session()->regenerate();


        AdminActivityLog::track("Login", "Logged in");

        return response()->json([
            'status' => true,
            'message' => 'Login successful.',
            'redirect' => route('admin.home'),
            'user' => [
                'id' => $admin->id,
                'name' => $admin->first_name . ' ' . $admin->last_name,
                'email' => $admin->email,
                'role' => $admin->role
            ],
        ]);
    }


    public function update2FA(Request $request)
    {
        try {

            $validated = $request->validate([
                'confirm_2_factor' => 'required|boolean',
            ], [
                'confirm_2_factor.required' => 'Please select 2FA option.',
                'confirm_2_factor.boolean' => 'Invalid 2FA value.',
            ]);

            Settings::set('confirm_2_factor', $validated['confirm_2_factor']);

            return back()->with('success', 'Two Factor Authentication setting updated successfully.');

        } catch (\Illuminate\Validation\ValidationException $e) {

            return back()
                ->withErrors($e->errors())
                ->withInput();

        } catch (\Throwable $e) {

            Log::error('Failed to update 2FA setting: ' . $e->getMessage());

            return back()->with('error', 'Something went wrong. Please try again.');
        }
    }


}
