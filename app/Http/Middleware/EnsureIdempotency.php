<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureIdempotency
{
    private const LOCK_TTL_SECONDS = 60;
    private const LOCK_WAIT_SECONDS = 10;
    private const CACHE_TTL_HOURS = 24;
    private const MAX_KEY_LENGTH = 255;

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, $required = 'false'): Response
    {
        # 1. Apply only to mutating HTTP methods
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $rawKey = $request->header('Idempotency-Key') ?? $request->header('idempotency_key');
        $key = is_string($rawKey) ? trim($rawKey) : '';

        # 2. Check if idempotency key is required but missing
        $isRequired = filter_var($required, FILTER_VALIDATE_BOOLEAN);

        if ($isRequired && $key === '') {
            return response()->json([
                'status'  => false,
                'message' => 'Idempotency-Key header is required for this endpoint.',
            ], 400);
        }

        # 3. If key is optional and not provided, skip idempotency logic
        if ($key === '') {
            return $next($request);
        }

        if (strlen($key) > self::MAX_KEY_LENGTH) {
            return response()->json([
                'status'  => false,
                'message' => 'Idempotency-Key header must not exceed 255 characters.',
            ], 400);
        }

        # 4. Scope cache & lock per actor + method + path + key (prevents cross-user leakage)
        $actorScope = $request->user()?->id ? 'user:' . $request->user()->id : 'ip:' . $request->ip();
        $scopedHash = sha1($actorScope . '|' . $request->method() . '|' . $request->path() . '|' . $key);
        $cacheKey   = 'idempotency:' . $scopedHash;
        $lockKey    = $cacheKey . ':lock';

        $payloadHash = $this->fingerprintRequest($request);
        $request->attributes->set('idempotency_key', $key);

        $lock = Cache::lock($lockKey, self::LOCK_TTL_SECONDS);
        $lockAcquired = false;

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
            $lockAcquired = true;

            # 5. Return cached response if present (verifying payload fingerprint)
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                if (!empty($cached['payload_hash']) && !hash_equals($cached['payload_hash'], $payloadHash)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Idempotency-Key has already been used with a different request payload.',
                    ], 422);
                }

                $decoded = json_decode((string) ($cached['content'] ?? ''), true);
                return response()
                    ->json($decoded, (int) ($cached['status'] ?? 200))
                    ->header('X-Idempotency-Replayed', 'true');
            }

            # 6. Execute the request
            $response = $next($request);

            # 7. Cache only confirmed successful JSON responses (never replay stale headers/cookies)
            $responseData = json_decode((string) $response->getContent(), true);
            $shouldCache = is_array($responseData) && (
                (($responseData['status'] ?? null) === true) ||
                (($responseData['success'] ?? null) === true)
            );

            if ($shouldCache) {
                Cache::put($cacheKey, [
                    'content'      => $response->getContent(),
                    'status'       => $response->status(),
                    'payload_hash' => $payloadHash,
                    'cached_at'    => now()->toIso8601String(),
                ], now()->addHours(self::CACHE_TTL_HOURS));
            }

            return $response;

        } catch (LockTimeoutException $e) {
            Log::warning('Idempotency lock timeout', [
                'actor' => $actorScope,
                'path'  => $request->path(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'A request with this Idempotency-Key is already in progress. Please retry shortly.',
            ], 409);
        } finally {
            if ($lockAcquired) {
                $lock->release();
            }
        }
    }

    private function fingerprintRequest(Request $request): string
    {
        $input = $request->all();
        if (!empty($input)) {
            $this->sortRecursive($input);
            return hash('sha256', json_encode($input));
        }

        return hash('sha256', (string) $request->getContent());
    }

    private function sortRecursive(array &$data): void
    {
        ksort($data);
        foreach ($data as &$value) {
            if (is_array($value)) {
                $this->sortRecursive($value);
            }
        }
    }
}
