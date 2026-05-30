<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\SavingsController;
use App\Http\Controllers\InsightController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\Payment\PaystackController;
use App\Http\Controllers\Payment\VTpassController;

Route::prefix('v1')->group(function () {

    // -----------------------------------------------
    // AUTH — Public routes
    // -----------------------------------------------
    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login',    [AuthController::class, 'login']);
    });

    // -----------------------------------------------
    // PAYSTACK WEBHOOK — Public, but signature-verified
    // -----------------------------------------------
    Route::post('payments/paystack/webhook', [PaystackController::class, 'webhook'])
        ->middleware('verify.paystack.webhook');

    // -----------------------------------------------
    // AUTHENTICATED ROUTES
    // -----------------------------------------------
    Route::middleware(['auth:sanctum', 'ensure.wallet.exists'])->group(function () {

        // Auth
        Route::prefix('auth')->group(function () {
            Route::post('logout',      [AuthController::class, 'logout']);
            Route::get('me',           [AuthController::class, 'me']);
            Route::post('2fa/enable',  [AuthController::class, 'enable2FA']);
            Route::post('2fa/verify',  [AuthController::class, 'verify2FA']);
            Route::post('2fa/disable', [AuthController::class, 'disable2FA']);
        });

        // Wallet
        Route::prefix('wallet')->group(function () {
            Route::get('/',                         [WalletController::class, 'show']);
            Route::post('fund/initiate',            [WalletController::class, 'initiateFunding']);
            Route::get('fund/verify/{reference}',   [WalletController::class, 'verifyFunding']);
            Route::post('withdraw',                 [WalletController::class, 'withdraw'])
                ->middleware('check.idempotency');
        });

        // Transactions
        Route::prefix('transactions')->group(function () {
            Route::get('/',    [TransactionController::class, 'index']);
            Route::get('{id}', [TransactionController::class, 'show']);
        });

        // Transfer
        Route::prefix('transfer')->group(function () {
            Route::post('/',      [TransferController::class, 'send'])
                ->middleware('check.idempotency');
            Route::get('lookup',  [TransferController::class, 'lookup']);
        });

        // Paystack (authenticated initiation)
        Route::prefix('payments/paystack')->group(function () {
            Route::post('initiate', [PaystackController::class, 'initiate']);
        });

        // Bill Payments (VTpass)
        Route::prefix('bills')->group(function () {
            Route::post('airtime',                          [VTpassController::class, 'buyAirtime'])
                ->middleware('check.idempotency');
            Route::post('data',                             [VTpassController::class, 'buyData'])
                ->middleware('check.idempotency');
            Route::post('electricity',                      [VTpassController::class, 'payElectricity'])
                ->middleware('check.idempotency');
            Route::get('electricity/validate/{meter}',      [VTpassController::class, 'validateMeter']);
            Route::get('data/plans',                        [VTpassController::class, 'getDataPlans']);
        });

        // Budgets
        Route::apiResource('budgets', BudgetController::class)
            ->except(['show']);

        // Savings
        Route::prefix('savings')->group(function () {
            Route::get('/',               [SavingsController::class, 'index']);
            Route::post('/',              [SavingsController::class, 'store']);
            Route::post('{id}/fund',      [SavingsController::class, 'fund']);
            Route::post('{id}/withdraw',  [SavingsController::class, 'withdraw']);
            Route::delete('{id}',         [SavingsController::class, 'destroy']);
        });

        // Insights
        Route::prefix('insights')->group(function () {
            Route::get('/',                    [InsightController::class, 'index']);
            Route::get('monthly-summary',      [InsightController::class, 'monthlySummary']);
            Route::get('spending-categories',  [InsightController::class, 'spendingCategories']);
            Route::post('refresh',             [InsightController::class, 'refresh']);
        });

        // Notifications
        Route::prefix('notifications')->group(function () {
            Route::get('/',            [NotificationController::class, 'index']);
            Route::post('read-all',    [NotificationController::class, 'markAllRead']);
            Route::post('{id}/read',   [NotificationController::class, 'markRead']);
            Route::delete('{id}',      [NotificationController::class, 'destroy']);
        });

        // Referrals
        Route::prefix('referrals')->group(function () {
            Route::get('/',           [ReferralController::class, 'index']);
            Route::get('stats',       [ReferralController::class, 'stats']);
            Route::post('apply',      [ReferralController::class, 'apply']);
            Route::post('regenerate', [ReferralController::class, 'regenerate']);
        });
    });
});