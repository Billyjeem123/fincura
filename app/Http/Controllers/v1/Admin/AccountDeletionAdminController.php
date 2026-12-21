<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Models\User;
use App\Notifications\AccountDeletionApprovedNotification;
use App\Notifications\AccountDeletionRejectedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AccountDeletionAdminController extends Controller
{
    /**
     * Display all account deletion requests
     */
    public function index()
    {
        // Load requests with soft-deleted users included
        $requests = AccountDeletionRequest::with(['user' => function($query) {
            $query->withTrashed(); // Include soft-deleted users
        }, 'processedBy'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Get counts by status
        $statusCounts = [
            'all' => AccountDeletionRequest::count(),
            'pending' => AccountDeletionRequest::pending()->count(),
            'approved' => AccountDeletionRequest::approved()->count(),
            'rejected' => AccountDeletionRequest::rejected()->count(),
        ];

        return view('dashboard.Trash.index', compact('requests', 'statusCounts'));

    }

    /**
     * Approve deletion request and soft delete user account
     */
    public function approve(Request $request, $id)
    {
        try {
            $request->validate([
                'admin_notes' => 'nullable|string|max:1000',
            ]);

            DB::beginTransaction();

            $deletionRequest = AccountDeletionRequest::findOrFail($id);

            if ($deletionRequest->status !== 'pending') {
                return back()->with('error', 'This request has already been processed');
            }

            // Get user before deletion (need for notification)
            $user = $deletionRequest->user;

            // Update deletion request
            $deletionRequest->update([
                'status' => 'approved',
                'processed_at' => now(),
                'processed_by' => Auth::guard('admin')->id(),
                'admin_notes' => $request->admin_notes,
            ]);

            // Soft delete the user account (aligned with AdminController::softDeleteUser)
            $user->update([
                'is_active'    => false,
                'device_token' => null,
                'email'        => $user->email . '_deleted_' . now()->timestamp,
            ]);

            if ($user->wallet) {
                $user->wallet->update(['status' => 'locked']);
            }

            $user->tokens()->delete();
            $user->delete(); // Soft delete

            DB::commit();

            // Send notification AFTER commit (outside transaction)
            try {
                // Load the user with trashed to send notification
                $userWithTrashed = User::withTrashed()->find($user->id);
                if ($userWithTrashed) {
                    $userWithTrashed->notify(new AccountDeletionApprovedNotification($deletionRequest));
                }
            } catch (\Exception $notificationException) {
                // Log notification error but don't fail the approval
                Log::error('Failed to send deletion approval notification: ' . $notificationException->getMessage());
            }

            return back()->with('success', 'Account deletion request approved and user account has been deactivated');

        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Failed to approve request: ' . $e->getMessage());
        }
    }

    /**
     * Reject deletion request
     */
    public function reject(Request $request, $id)
    {
        try {
            $request->validate([
                'admin_notes' => 'required|string|max:1000',
            ]);

            $deletionRequest = AccountDeletionRequest::findOrFail($id);

            if ($deletionRequest->status !== 'pending') {
                return back()->with('error', 'This request has already been processed');
            }

            // Get user before updating (for notification)
            $user = $deletionRequest->user;

            $deletionRequest->update([
                'status' => 'rejected',
                'processed_at' => now(),
                'processed_by' => Auth::guard('admin')->id(),
                'admin_notes' => $request->admin_notes,
            ]);

            // Send notification AFTER update
            try {
                if ($user) {
                    $user->notify(new AccountDeletionRejectedNotification($deletionRequest));
                }
            } catch (\Exception $notificationException) {
                // Log notification error but don't fail the rejection
                Log::error('Failed to send deletion rejection notification: ' . $notificationException->getMessage());
            }

            return back()->with('success', 'Account deletion request has been rejected');

        } catch (\Exception $e) {
            return back()->with('error', 'Failed to reject request: ' . $e->getMessage());
        }
    }

    /**
     * View deletion request details
     */
    public function show($id)
    {
        $deletionRequest = AccountDeletionRequest::with(['user' => function($query) {
            $query->withTrashed(); // Include soft-deleted user
        }, 'processedBy'])->findOrFail($id);

        return view('admin.account-deletion.show', compact('deletionRequest'));
    }

    /**
     * Permanently delete user (use with extreme caution)
     */
    public function permanentDelete($id)
    {
        try {
            $deletionRequest = AccountDeletionRequest::findOrFail($id);

            if ($deletionRequest->status !== 'approved') {
                return back()->with('error', 'Can only permanently delete approved requests');
            }

            $user = User::withTrashed()->find($deletionRequest->user_id);

            if ($user) {
                // This will permanently delete the user
                $user->forceDelete();
            }

            return back()->with('success', 'User account has been permanently deleted');

        } catch (\Exception $e) {
            return back()->with('error', 'Failed to permanently delete: ' . $e->getMessage());
        }
    }
}
