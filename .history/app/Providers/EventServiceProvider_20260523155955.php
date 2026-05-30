<?php

namespace App\Providers;

use App\Events\BudgetLimitApproaching;
use App\Events\MoneyTransferred;
use App\Events\WalletFunded;
use App\Listeners\CheckSavingsAutoDebit;
use App\Listeners\NotifyUserOnTransaction;
use App\Listeners\UpdateBudgetOnTransaction;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * Each event maps to one or more listeners.
     * Listeners that implement ShouldQueue run asynchronously.
     */
    protected $listen = [

        // -----------------------------------------------
        // WALLET FUNDED
        // Fires after Paystack webhook processes a deposit
        // -----------------------------------------------
        WalletFunded::class => [
            NotifyUserOnTransaction::class . '@handleWalletFunded',
            CheckSavingsAutoDebit::class   . '@handleWalletFunded',
            UpdateBudgetOnTransaction::class . '@handleWalletFunded',
        ],

        // -----------------------------------------------
        // MONEY TRANSFERRED
        // Fires after peer-to-peer transfer completes
        // -----------------------------------------------
        MoneyTransferred::class => [
            NotifyUserOnTransaction::class   . '@handleMoneyTransferred',
            UpdateBudgetOnTransaction::class . '@handleMoneyTransferred',
            CheckSavingsAutoDebit::class     . '@handleMoneyTransferred',
        ],

        // -----------------------------------------------
        // BUDGET LIMIT APPROACHING
        // Fires inside BudgetService.trackSpending()
        // -----------------------------------------------
        BudgetLimitApproaching::class => [
            NotifyUserOnTransaction::class . '@handleBudgetLimitApproaching',
        ],

    ];

    public function boot(): void
    {
        //
    }

    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}