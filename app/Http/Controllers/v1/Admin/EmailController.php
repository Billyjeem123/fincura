<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Mail\MassEmail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class EmailController extends Controller
{
     public  function index()
     {

         return view('dashboard.email.mass-email');

     }


    /**
     * Handles the dispatch of the mass email to all users.
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function send(Request $request)
    {
        // 1. Validation
        $request->validate([
            'subject' => 'required|string|max:255',
            'message' => 'required|string|max:2000',
        ]);

        $subject = $request->input('subject');
        $body = $request->input('message');

        try {
            $totalUsers = 0;
            User::where('email_verified_at', '!=', null)->chunk(100, function ($users) use ($subject, $body, &$totalUsers) {
                foreach ($users as $user) {
                    Mail::to($user->email)->queue(new MassEmail($subject, $body, $user));
                    $totalUsers++;
                }
            });

            Log::info("Mass Email Dispatch successful. Total users queued: " . $totalUsers);

            return back()
                ->with('success', "Successfully queued mass email to $totalUsers users. Emails will be sent shortly.");


        } catch (\Exception $e) {
            Log::error("Mass Email Dispatch failed: " . $e->getMessage());
            return redirect()->route('admin.mass_email_form')
                ->with('error', 'An error occurred during dispatch. Check logs for details.');
        }
    }
}
