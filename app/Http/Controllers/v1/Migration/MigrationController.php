<?php

namespace App\Http\Controllers\v1\Migration;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VirtualAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MigrationController extends Controller
{
    /**
     * Manually replay the initial balance migration for a specific user.
     */
    public function replayMigration(Request $request): JsonResponse
    {
        // Optional safety check for admin middleware or secret token
        $user = User::find($request->user_id);
        $userId = $request->user_id;

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => "User with ID {$request->user_id} not found.",
            ], 404);
        }

        $account = VirtualAccount::where('user_id', $request->user_id)->where('provider', 'safehaven')->first();

        if (!$account) {
            return response()->json([
                'status' => false,
                'message' => "Virtual account not found for user ID {$request->user_id}.",
            ], 404);
        }

        try {
            DB::transaction(function () use ($userId, $user, $account) {
                // 1. Reset user migration flag
                DB::table('users')
                    ->where('id', $userId)
                    ->update([
                        'has_received_migration_transfer' => false,
                        'updated_at' => now(),
                    ]);

                // 2. Remove the transaction log idempotency key block
                DB::table('transaction_logs')
                    ->where('idempotency_key', 'initial-balance-migration-' . $userId)
                    ->delete();
            });

            // 3. Dispatch the migration event
            event(new \App\Events\InitialBalanceTransferTriggered($user, $account));

            return response()->json([
                'status' => true,
                'message' => "Migration successfully reset and queued for user ID {$userId}.",
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to replay migration: ' . $e->getMessage(),
            ], 500);
        }
    }
}
