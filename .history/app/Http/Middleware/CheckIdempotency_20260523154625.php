<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class CheckIdempotency
{
    /**
     * How long we cache idempotency results.
     * 24 hours covers network retries.
     * Beyond that, a new request should be treated as intentional.
     */
    private const TTL_HOURS = 24;

    public function handle(Request $request, Closure $next): Response
    {
        $idempotencyKey = $request->header('Idempotency-Key');

        // Key is required on all POST money routes that use this middleware
        if (!$idempotencyKey) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key header is required for this request.',
                'code'    => 'MISSING_IDEMPOTENCY_KEY',
            ], 422);
        }

        // Validate key format — must be UUID or alphanumeric (32–64 chars)
        if (!$this->isValidKey($idempotencyKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key must be a valid UUID or alphanumeric string (32–64 characters).',
                'code'    => 'INVALID_IDEMPOTENCY_KEY',
            ], 422);
        }

        $userId   = $request->user()->id;
        $cacheKey = "idempotency:{$userId}:{$idempotencyKey}";

        // Check if we've already processed this exact key for this user
        if (Cache::has($cacheKey)) {
            $cachedResponse = Cache::get($cacheKey);

            \Log::info("Idempotency hit — returning cached response", [
                'user_id'         => $userId,
                'idempotency_key' => $idempotencyKey,
            ]);

            // Return the original response exactly as it was
            return response()->json(
                array_merge($cachedResponse['body'], [
                    'idempotent' => true,  // Signal to client this is a replay
                ]),
                $cachedResponse['status']
            );
        }

        // Mark as in-flight to prevent race conditions on concurrent retries
        $inFlightKey = "idempotency_lock:{$userId}:{$idempotencyKey}";

        if (Cache::has($inFlightKey)) {
            return response()->json([
                'success' => false,
                'message' => 'A request with this Idempotency-Key is currently being processed. Please wait and retry.',
                'code'    => 'REQUEST_IN_FLIGHT',
            ], 409);
        }

        // Lock for 30 seconds (enough for any DB transaction to complete)
        Cache::put($inFlightKey, true, now()->addSeconds(30));

        // Process the actual request
        $response = $next($request);

        // Release in-flight lock
        Cache::forget($inFlightKey);

        // Only cache successful responses (2xx)
        // Don't cache 4xx/5xx — those should be retryable with same key
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $body = json_decode($response->getContent(), true);

            Cache::put($cacheKey, [
                'body'   => $body,
                'status' => $response->getStatusCode(),
            ], now()->addHours(self::TTL_HOURS));
        }

        return $response;
    }

    /**
     * Accept UUID v4 format or alphanumeric strings (32–64 chars).
     * This covers clients using Str::uuid(), nanoid, or custom keys.
     */
    private function isValidKey(string $key): bool
    {
        // UUID v4 format
        $isUuid = (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $key
        );

        // Alphanumeric fallback (32–64 chars)
        $isAlphanumeric = (bool) preg_match('/^[a-zA-Z0-9_\-]{32,64}$/', $key);

        return $isUuid || $isAlphanumeric;
    }
}