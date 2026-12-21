<?php

namespace App\Http\Controllers\v1\Admin;

use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\BroadcastMessageRequest;
use App\Jobs\SendBroadcastPushJob;
use App\Models\AdminActivityLog;
use App\Models\User;
use App\Notifications\BulkPushNotification;
use App\Notifications\PushNotification;
use App\Services\FCMService;
use App\Services\FirebaseCredentialsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PushNotificationController extends Controller
{
    /**
     * Send broadcast message to users
     */
    public function sendBroadcast(BroadcastMessageRequest $request)
    {
        try {
            $validated = $request->validated();
            $recipientType = $validated['recipient_type'];
            $specificUsers = $validated['specific_users'] ?? [];

            $reachableQuery = User::query()
                ->whereNotNull('device_token')
                ->where('device_token', '!=', '');

            if ($recipientType === 'specific') {
                $ids = array_values(array_filter(array_map('intval', $specificUsers)));
                if (empty($ids)) {
                    return back()->with('error', 'No specific users were selected.');
                }
                $reachableQuery->whereIn('id', $ids);
            }

            $reachableCount = $reachableQuery->count();

            if ($reachableCount === 0) {
                return back()->with('error', 'No reachable recipients with registered push device tokens were found.');
            }

            SendBroadcastPushJob::dispatch(
                $validated['announcement_title'],
                $validated['announcement_message'],
                $recipientType,
                $specificUsers,
                [
                    'priority' => $validated['priority'] ?? 'high',
                    'category' => 'general',
                ]
            );

            return back()->with('success', "Announcement queued for delivery to {$reachableCount} reachable user(s).");
        } catch (\Exception $e) {
            Log::error('Broadcast message failed: ' . $e->getMessage());
            return back()->with('error', 'An error occurred while queueing the announcement. Please try again.');
        }
    }

    /**
     * Show dynamic Firebase Push Notification Settings page.
     */
    public function settings(FirebaseCredentialsService $credentialsService)
    {
        $status = $credentialsService->getStatusSummary();
        $registeredDevices = User::whereNotNull('device_token')
            ->where('device_token', '!=', '')
            ->count();

        return view('dashboard.push-notification.settings', compact('status', 'registeredDevices'));
    }

    /**
     * Save uploaded firebase.json (encrypted in DB) and/or VAPID key.
     */
    public function saveSettings(Request $request, FirebaseCredentialsService $credentialsService)
    {
        $validated = $request->validate([
            'firebase_json' => 'nullable|file|mimetypes:application/json,text/plain|max:512',
            'vapid_key'     => 'nullable|string|max:512',
        ]);

        try {
            if ($request->hasFile('firebase_json')) {
                $rawJson = $request->file('firebase_json')->get();
                $credentialsService->saveFromRawJson($rawJson, $validated['vapid_key'] ?? null);
                AdminActivityLog::track('PushNotification', 'Uploaded encrypted Firebase service account credentials');

                return back()->with('success', 'Firebase credentials verified, encrypted, and saved successfully.');
            }

            if (array_key_exists('vapid_key', $validated)) {
                $credentialsService->saveVapidKey($validated['vapid_key']);
                AdminActivityLog::track('PushNotification', 'Updated Firebase VAPID key');

                return back()->with('success', 'Firebase VAPID key updated successfully.');
            }

            return back()->with('error', 'Please upload a firebase.json file or enter a VAPID key.');
        } catch (\Throwable $e) {
            Log::error('[FIREBASE-SETTINGS] Failed saving credentials: ' . $e->getMessage());
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Remove DB-stored Firebase credentials.
     */
    public function deleteSettings(FirebaseCredentialsService $credentialsService)
    {
        $credentialsService->clear();
        AdminActivityLog::track('PushNotification', 'Removed database-stored Firebase credentials');

        return back()->with('success', 'Database-stored Firebase credentials removed.');
    }

    /**
     * Send an immediate test push notification to a specific user (optionally updating device_token).
     */
    public function sendTestPush(Request $request, FCMService $fcm)
    {
        $validated = $request->validate([
            'user_id'      => 'required|integer|exists:users,id',
            'device_token' => 'nullable|string|max:1000',
            'title'        => 'required|string|max:150',
            'message'      => 'required|string|max:500',
        ]);

        $user = User::findOrFail($validated['user_id']);

        if (!empty($validated['device_token'])) {
            $user->update(['device_token' => trim($validated['device_token'])]);
            $user->refresh();
        }

        $result = $fcm->sendToUser(
            $user,
            $validated['title'],
            $validated['message'],
            ['test' => true, 'user_id' => $user->id],
            ['category' => 'general']
        );

        if ($result['success'] ?? false) {
            return back()->with('success', "Test push notification sent successfully to User #{$user->id}!");
        }

        return back()->with('error', 'Test push failed: ' . ($result['message'] ?? 'Unknown error'));
    }

    /**
     * Get users for API endpoints (for dynamic loading)
     */
    public function getUsers(Request $request)
    {
        try {
            $type = $request->get('type', 'all');
            $search = $request->get('search', '');

            $query = User::query();

            // Add search functionality
            if (!empty($search)) {
                $query->where(function($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            }

            switch ($type) {
                case 'all':
                    $users = $query->select('id', 'first_name', 'email', 'device_token')->get();
                    break;
                case 'active':
                    $users = $query->where('is_account_restricted', true)
                        ->select('id', 'first_name', 'email', 'device_token')
                        ->get();
                    break;
                case 'inactive':
                    $users = $query->where('is_account_restricted', false)
                        ->select('id', 'first_name', 'email')
                        ->get();
                    break;
                default:
                    $users = collect();
            }

            return response()->json([
                'success' => true,
                'users' => $users,
                'total_count' => $users->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to get users: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to load users'
            ], 500);
        }
    }

    /**
     * Get recipients based on type
     */
    private function getRecipients(string $type, array $specificUsers = [])
    {
        switch ($type) {
            case 'all':
                return User::get();
            case 'specific':
                return User::whereIn('id', $specificUsers)->get();
            default:
                return collect();
        }
    }

    /**
     * Send push notification to a user
     * Replace this with your actual push notification service
     */

    private function sendPushNotification($user, $data)
    {
        try {
            if (!$user->device_token) {
                return;
            }
            $options = [
                'category' => 'transaction',
            ];
            $user->notify(
                (new BulkPushNotification(
                    $data['title'],
                    $data['message'],
                    $options
                ))
            );
        } catch (\Exception $e) {
            Log::warning("Push notification failed for user {$user->id}: " . $e->getMessage());
        }
    }



    /**
     * Store notification record in database (optional)
     */
    private function storeNotificationRecord($userId, $data)
    {
        // Optional: Store notification history in database
        /*
        DB::table('push_notifications')->insert([
            'user_id' => $userId,
            'title' => $data['title'],
            'message' => $data['message'],
            'priority' => $data['priority'],
            'sent_at' => $data['sent_at'],
            'created_at' => now(),
            'updated_at' => now()
        ]);
        */
    }


    /**
     * Get users for dropdown (AJAX endpoint)
     */
    public function getUsersForDropdown(Request $request)
    {
        try {
            $type = $request->get('type', 'all');
            $limit = $request->get('limit', 100); // Limit for performance

            $query = User::query();

            switch ($type) {
                case 'all':
                    $users = $query
                        ->select('id', 'first_name', 'email', 'device_token')
                        ->limit($limit)
                        ->get();
                    $totalCount = User::count();
                    break;

                case 'specific':
                    // For specific selection, return a manageable list
                    $users = $query
                        ->select('id', 'first_name', 'email')
                        ->orderBy('first_name')
                        ->limit($limit)
                        ->where('email', 'billyhadiattaofeeq@gmail.com')
                        ->get();
                    $totalCount = $users->count();
                    break;

                default:
                    $users = collect();
                    $totalCount = 0;
            }

            return response()->json([
                'success' => true,
                'users' => $users,
                'total_count' => $totalCount
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load users',
                'data'  => Utility::getExceptionDetails($e)
            ], 500);
        }
    }
}
