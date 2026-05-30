<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyPaystackWebhook
{
    /**
     * Paystack signs every webhook with HMAC SHA512.
     * We verify the signature before processing ANY webhook event.
     * If signature is invalid → return 400 immediately.
     * Paystack will retry on non-200 — but we never want to process
     * a forged payload, so rejecting is correct here.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $paystackSecret = config('services.paystack.secret_key');

        if (!$paystackSecret) {
            \Log::critical('PAYSTACK_SECRET_KEY is not set. Webhook verification impossible.');

            return response('Configuration error.', 500);
        }

        // Paystack sends signature in x-paystack-signature header
        $signature = $request->header('x-paystack-signature');

        if (!$signature) {
            \Log::warning('Paystack webhook received with no signature header.', [
                'ip' => $request->ip(),
            ]);

            return response('Unauthorized — missing signature.', 401);
        }

        // Recompute expected signature from raw body
        $rawBody = $request->getContent();
        $expectedSignature = hash_hmac('sha512', $rawBody, $paystackSecret);

        // Constant-time comparison to prevent timing attacks
        if (!hash_equals($expectedSignature, $signature)) {
            \Log::warning('Paystack webhook signature mismatch — possible forgery.', [
                'ip'                  => $request->ip(),
                'received_signature'  => $signature,
                'expected_signature'  => $expectedSignature,
            ]);

            return response('Unauthorized — invalid signature.', 401);
        }

        // Ensure the payload is valid JSON
        $payload = json_decode($rawBody, true);

        if (json_last_error() !== JSON_ERROR_NONE || !isset($payload['event'])) {
            \Log::warning('Paystack webhook payload is malformed.', [
                'raw_body' => $rawBody,
            ]);

            return response('Bad request — malformed payload.', 400);
        }

        // Prevent replay attacks — reject events older than 5 minutes
        // (Paystack sends webhooks almost immediately; large delays are suspicious)
        if (isset($payload['data']['created_at'])) {
            $eventTime = strtotime($payload['data']['created_at']);

            if ($eventTime && (time() - $eventTime) > 300) {
                \Log::warning('Paystack webhook event is too old — possible replay attack.', [
                    'event'      => $payload['event'],
                    'created_at' => $payload['data']['created_at'],
                    'age_seconds' => time() - $eventTime,
                ]);

                // Still return 200 so Paystack stops retrying — but don't process it
                return response('OK', 200);
            }
        }

        \Log::info('Paystack webhook verified.', [
            'event'     => $payload['event'],
            'reference' => $payload['data']['reference'] ?? 'N/A',
        ]);

        return $next($request);
    }
}