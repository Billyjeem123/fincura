<?php


namespace App\Http\Middleware;

use Closure;
use App\Models\VirtualCard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureStrowalletKycNotPending
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user) {
            $existingCard = VirtualCard::where('user_id', $user->id)
                ->where('provider', 'strowallet')
                ->first();

            if ($existingCard) {
                if ($existingCard->card_status === 'pending') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Your card verification is currently ongoing. Please wait for approval before attempting again.',
                        'data' => [
                            'card_status' => $existingCard->card_status,
                        ],
                        'status_code' => 400
                    ], 400);
                }

            }
        }

        return $next($request);
    }
}
