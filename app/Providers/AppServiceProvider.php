<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Http\Resources\Json\JsonResource;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind services to container (for dependency injection in controllers)
        $this->app->singleton(\App\Services\WalletService::class);
        $this->app->singleton(\App\Services\TransactionService::class);
        $this->app->singleton(\App\Services\NotificationService::class);
        $this->app->singleton(\App\Services\BudgetService::class);
        $this->app->singleton(\App\Services\SavingsService::class);
        $this->app->singleton(\App\Services\InsightService::class);
        $this->app->singleton(\App\Services\ReferralService::class);
        $this->app->singleton(\App\Services\PaystackService::class);
        $this->app->singleton(\App\Services\VTpassService::class);
        $this->app->singleton(\App\Services\TransferService::class);
    }

    public function boot(): void
    {
        // Remove wrapping data key from JSON resources
        JsonResource::withoutWrapping();
    }
}