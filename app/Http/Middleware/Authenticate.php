<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    public function handle($request, Closure $next, ...$guards)
    {
        $this->authenticate($request, $guards);

        $user = $request->user();
        if ($user && method_exists($user, 'getAccountBlockReason')) {
            $reason = $user->getAccountBlockReason();
            if ($reason !== null) {
                if (method_exists($user, 'currentAccessToken')) {
                    $user->currentAccessToken()?->delete();
                }

                return response()->json([
                    'status'  => false,
                    'success' => false,
                    'message' => $reason,
                ], 403);
            }
        }

        return $next($request);
    }

    /**
     * Get the path the user should be redirected to when they are not authenticated.
     */
    protected function redirectTo(Request $request): ?string
    {
        return $request->expectsJson() ? null : route('login');
    }
}
