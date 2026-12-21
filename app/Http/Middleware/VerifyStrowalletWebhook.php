<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class VerifyStrowalletWebhook
{
    public function handle(Request $request, Closure $next)
    {
        $signature = $request->header('X-Strowallet-Signature');
        $secret = config('services.strowallet.secret');

        if (empty($signature) || empty($secret)) {
            Log::warning('Missing Strowallet webhook signature or secret configuration', [
                'ip' => $request->ip(),
                'path' => $request->path(),
            ]);

            return response()->json(['error' => 'Unauthorized webhook request'], 401);
        }

        $payload = $request->getContent();
        $expectedSignature = hash_hmac('sha256', $payload, $secret);

        if (!hash_equals($expectedSignature, $signature)) {
            Log::error('Invalid Strowallet webhook signature', [
                'ip' => $request->ip(),
                'path' => $request->path(),
            ]);

            return response()->json(['error' => 'Invalid signature'], 401);
        }

        return $next($request);
    }
}
