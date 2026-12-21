<?php

namespace App\Http\Controllers\v1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Models\AccountDeletionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AccountDeletionController extends Controller
{
    /**
     * Submit account deletion request
     */
    public function requestDeletion(GlobalRequest $request): JsonResponse
    {
        try {
            $validatedData = $request->validated();
            $user = Auth::user();

            $existingRequest = AccountDeletionRequest::where('user_id', $user->id)
                ->where('status', 'pending')
                ->first();

            if ($existingRequest) {
                return response()->json([
                    'success' => false,
                    'message' => 'You already have a pending deletion request',
                    'data' => null
                ], 400);
            }

            // Create deletion request
            $deletionRequest = AccountDeletionRequest::create([
                'user_id' => $user->id,
                'reason' => $validatedData['reason'] ?? null,
                'additional_info' => $validatedData['additional_info'] ?? null,
                'status' => 'pending',
                'requested_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Account deletion request submitted successfully. Our team will review it shortly.',
                'data' => [
                    'request_id' => $deletionRequest->id,
                    'status' => $deletionRequest->status,
                    'requested_at' => $deletionRequest->requested_at->format('Y-m-d H:i:s'),
                ]
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit deletion request: ' . $e->getMessage(),
                'data' => null
            ], 500);
        }
    }

    /**
     * Check deletion request status
     */
    public function checkStatus(): JsonResponse
    {
        try {
            $user = Auth::user();

            $deletionRequest = AccountDeletionRequest::where('user_id', $user->id)
                ->latest()
                ->first();

            if (!$deletionRequest) {
                return response()->json([
                    'success' => true,
                    'message' => 'No deletion request found',
                    'data' => null
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Deletion request status retrieved',
                'data' => [
                    'request_id' => $deletionRequest->id,
                    'status' => $deletionRequest->status,
                    'reason' => $deletionRequest->reason,
                    'requested_at' => $deletionRequest->requested_at->format('Y-m-d H:i:s'),
                    'processed_at' => $deletionRequest->processed_at?->format('Y-m-d H:i:s'),
                    'admin_notes' => $deletionRequest->admin_notes,
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to check status: ' . $e->getMessage(),
                'data' => null
            ], 500);
        }
    }

    /**
     * Cancel deletion request
     */
    public function cancelRequest(): JsonResponse
    {
        try {
            $user = Auth::user();

            $deletionRequest = AccountDeletionRequest::where('user_id', $user->id)
                ->where('status', 'pending')
                ->latest()
                ->first();

            if (!$deletionRequest) {
                return response()->json([
                    'success' => false,
                    'message' => 'No pending deletion request found',
                    'data' => null
                ], 404);
            }

            $deletionRequest->delete();

            return response()->json([
                'success' => true,
                'message' => 'Deletion request cancelled successfully',
                'data' => null
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel request: ' . $e->getMessage(),
                'data' => null
            ], 500);
        }
    }
}
