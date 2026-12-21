<?php

namespace App\Http\Controllers\v1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PasswordResetController extends Controller
{
    public function showResetForm(Request $request)
    {
        $email = $request->query('email');
        $token = $request->query('token');

        return view('home.change-password', compact('email', 'token'));
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'token' => 'required',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        // 1. Verify token & expiration
        $record = DB::table('password_resets')->where('email', $request->email)->first();

        if (!$record) {
            return back()->with('error', 'Invalid or expired reset token.');
        }

        $expireMinutes = (int) config('auth.passwords.users.expire', 60);
        if (!$record->created_at || Carbon::parse($record->created_at)->addMinutes($expireMinutes)->isPast()) {
            DB::table('password_resets')->where('email', $request->email)->delete();
            return back()->with('error', 'Invalid or expired reset token.');
        }

        if (!Hash::check($request->token, $record->token)) {
            return back()->with('error', 'Invalid or expired reset token.');
        }

        // 2. Update password
        $user = User::where('email', $request->email)->first();
        $user->password = Hash::make($request->new_password);
        $user->save();

        DB::table('password_resets')->where('email', $request->email)->delete();

        return back()->with('success', 'Password successfully updated! You can now log in.');
    }


}
