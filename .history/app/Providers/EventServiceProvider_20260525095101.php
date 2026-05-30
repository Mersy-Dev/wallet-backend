<?php

namespace App\Providers;

use App\Events\MoneyTransferred;
use App\Events\WalletFunded;
use App\Events\BudgetLimitApproaching;

use App\Listeners\UpdateBudgetOnTransaction;
use App\Listeners\NotifyUserOnTransaction;
use App\Listeners\CheckSavingsAutoDebit;
use App\Listeners\CreditReferralOnFirstTransaction;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /*
    |--------------------------------------------------------------------------
    | HOW MULTI-METHOD LISTENERS WORK IN LARAVEL
    |--------------------------------------------------------------------------
    | When a listener is registered under an event, Laravel looks for:
    |   1. handle()             — standard single-event listener
    |   2. handle{EventName}()  — e.g. handleWalletFunded(), handleMoneyTransferred()
    |
    | Your listeners use the multi-method pattern (handleWalletFunded, etc.)
    | so each listener is registered under each event it handles.
    |--------------------------------------------------------------------------
    */

    protected $listen = [

        // -----------------------------------------------
        // WalletFunded
        // -----------------------------------------------
        WalletFunded::class => [
            NotifyUserOnTransaction::class,   // calls handleWalletFunded()
            CheckSavingsAutoDebit::class,     // calls handleWalletFunded()
            UpdateBudgetOnTransaction::class, // calls handleWalletFunded()
        ],

        // -----------------------------------------------
        // MoneyTransferred
        // -----------------------------------------------
        MoneyTransferred::class => [
            NotifyUserOnTransaction::class,          // calls handleMoneyTransferred()
            UpdateBudgetOnTransaction::class,         // calls handleMoneyTransferred()
            CheckSavingsAutoDebit::class,             // calls handleMoneyTransferred()
            CreditReferralOnFirstTransaction::class,  // calls handle()
        ],

        // -----------------------------------------------
        // BudgetLimitApproaching
        // -----------------------------------------------
        BudgetLimitApproaching::class => [
            NotifyUserOnTransaction::class, // calls handleBudgetLimitApproaching()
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