<?php

namespace App\Listeners;

use App\Events\MoneyTransferred;
use App\Events\WalletFunded;
use App\Models\Transaction;
use App\Services\BudgetService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class UpdateBudgetOnTransaction implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Run this listener on the default queue.
     * Budget tracking is important but not as critical
     * as the transaction itself, so we queue it.
     */
    public string $queue = 'default';
    public int $tries    = 3;
    public array $backoff = [10, 30];

    public function __construct(
        private BudgetService $budgetService,
    ) {}

    // -----------------------------------------------
    // LISTEN TO MULTIPLE EVENTS
    // -----------------------------------------------

    /**
     * Returns the events this listener handles.
     * Registered in EventServiceProvider.
     */

    // -----------------------------------------------
    // HANDLE MoneyTransferred
    // Track the sender's spending against their budgets
    // -----------------------------------------------

    public function handleMoneyTransferred(MoneyTransferred $event): void
    {
        try {
            $category = $event->debitTransaction->metadata['category'] ?? 'transfer';

            $this->budgetService->trackSpending(
                user:     $event->sender,
                amount:   $event->amount,
                category: $category
            );

            Log::info("Budget tracked for transfer", [
                'user_id'  => $event->sender->id,
                'amount'   => $event->amount,
                'category' => $category,
            ]);

        } catch (\Exception $e) {
            // Budget tracking failure must NEVER affect the transaction result
            Log::error("UpdateBudgetOnTransaction failed for MoneyTransferred", [
                'user_id' => $event->sender->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    // -----------------------------------------------
    // HANDLE WalletFunded
    // Deposits don't affect budgets — but we log it
    // for spending pattern analysis
    // -----------------------------------------------

    public function handleWalletFunded(WalletFunded $event): void
    {
        // Deposits are income, not spending — no budget update needed.
        // This handler exists as a hook for future income-tracking features.
        Log::info("WalletFunded received by UpdateBudgetOnTransaction — no budget action needed.", [
            'user_id' => $event->user->id,
            'amount'  => $event->amount,
        ]);
    }

    // -----------------------------------------------
    // HANDLE FAILED
    // -----------------------------------------------

    public function failed(mixed $event, \Throwable $exception): void
    {
        Log::error("UpdateBudgetOnTransaction listener permanently failed", [
            'error' => $exception->getMessage(),
        ]);
    }
}