<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withProviders([
    App\Providers\EventServiceProvider::class,
])
    ->withMiddleware(function (Middleware $middleware) {

        // Register named aliases — used in routes/api.php
        $middleware->alias([
            'ensure.wallet.exists'      => \App\Http\Middleware\EnsureWalletExists::class,
            'check.idempotency'         => \App\Http\Middleware\CheckIdempotency::class,
            'verify.paystack.webhook'   => \App\Http\Middleware\VerifyPaystackWebhook::class,
        ]);

        // Exclude Paystack webhook from CSRF (it's an external POST)
        $middleware->validateCsrfTokens(except: [
            'api/v1/payments/paystack/webhook',
        ]);

    })
    
    ->withExceptions(function (Exceptions $exceptions) {

        // Return JSON errors for all API routes
        $exceptions->renderable(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors'  => $e->errors(),
                ], 422);
            }
        });

        $exceptions->renderable(function (\Illuminate\Database\Eloquent\ModelNotFoundException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Resource not found.',
                ], 404);
            }
        });

        $exceptions->renderable(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated. Please log in.',
                ], 401);
            }
        });

        $exceptions->renderable(function (\Exception $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                $statusCode = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500;

                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage() ?: 'An unexpected error occurred.',
                ], $statusCode);
            }
        });

    })
    ->create();