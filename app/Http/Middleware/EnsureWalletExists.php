<?php

namespace App\Http\Middleware;

use App\Models\Wallet;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureWalletExists
{
    /**
     * Runs on every authenticated request.
     * If somehow a user has no wallet (e.g. created via seeder/admin),
     * we auto-create one rather than letting the app crash.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        // Wallet missing — create it silently
        if (!$user->wallet) {
            Wallet::create([
                'user_id'        => $user->id,
                'balance'        => 0.00,
                'ledger_balance' => 0.00,
                'currency'       => 'NGN',
                'daily_limit'    => 50000.00,
                'is_frozen'      => false,
            ]);

            \Log::warning("Wallet auto-created for user {$user->id} via middleware.");
        }

        // Wallet exists but is frozen — block ALL money-related routes
        if ($user->wallet->is_frozen && $this->isMoneyRoute($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Your wallet has been frozen. Please contact support to resolve this.',
                'code'    => 'WALLET_FROZEN',
            ], 403);
        }

        return $next($request);
    }

    /**
     * Determine if the current route involves money movement.
     * Read-only routes (GET wallet, GET transactions) are still allowed
     * even when frozen so the user can see their balance and history.
     */
    private function isMoneyRoute(Request $request): bool
    {
        $moneyRoutes = [
            'wallet/fund',
            'wallet/withdraw',
            'transfer',
            'bills/airtime',
            'bills/data',
            'bills/electricity',
            'savings/*/fund',
            'savings/*/withdraw',
        ];

        foreach ($moneyRoutes as $pattern) {
            // Convert wildcard pattern to regex
            $regex = '#' . str_replace('\*', '[^/]+', preg_quote($pattern, '#')) . '#';
            if (preg_match($regex, $request->path())) {
                return true;
            }
        }

        return false;
    }
}