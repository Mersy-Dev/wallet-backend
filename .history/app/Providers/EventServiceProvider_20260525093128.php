<?php

namespace App\Providers;

use App\Events\MoneyTransferred;
use App\Events\WalletFunded;
use App\Events\BudgetLimitApproaching;
use App\Listeners\UpdateBudgetOnTransaction;
use App\Listeners\CreditReferralOnFirstTransaction;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    protected $listen = [

        MoneyTransferred::class => [
            UpdateBudgetOnTransaction::class,
            CreditReferralOnFirstTransaction::class,
        ],

        WalletFunded::class => [
            // Add listeners here if needed
        ],

        BudgetLimitApproaching::class => [
            // Add listeners here if needed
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