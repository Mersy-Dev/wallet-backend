<?php

namespace App\Listeners;

use App\Events\WalletFunded;
use App\Events\MoneyTransferred;
use App\Models\SavingsGoal;
use App\Services\SavingsService;
use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class CheckSavingsAutoDebit implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Auto-debit runs after wallet is funded.
     * Delay by 5 seconds to ensure the funding
     * transaction is fully committed first.
     */
    public string $queue = 'default';
    public int $tries    = 3;
    public array $backoff = [15, 60];
    public int $delay    = 5;

    public function __construct(
        private SavingsService $savingsService,
        private NotificationService $notificationService,
    ) {}

    // -----------------------------------------------
    // HANDLE WalletFunded
    //
    // When a wallet is funded, check if the user has
    // any active auto-save goals that should trigger
    // on deposit (e.g. "save 10% of every deposit")
    // -----------------------------------------------

    public function handleWalletFunded(WalletFunded $event): void
    {
        $user = $event->user;

        // Find goals that auto-save on deposit trigger
        $autoSaveOnDepositGoals = SavingsGoal::where('user_id', $user->id)
            ->where('auto_save', true)
            ->where('auto_save_frequency', 'on_deposit')
            ->where('is_completed', false)
            ->get();

        if ($autoSaveOnDepositGoals->isEmpty()) {
            return;
        }

        foreach ($autoSaveOnDepositGoals as $goal) {
            try {
                $saveAmount = $goal->auto_save_amount;

                // Ensure wallet still has enough after funding
                $freshWallet = $user->wallet->fresh();

                if ($freshWallet->balance < $saveAmount) {
                    Log::info("CheckSavingsAutoDebit — insufficient balance for auto-save", [
                        'user_id'     => $user->id,
                        'goal_id'     => $goal->id,
                        'save_amount' => $saveAmount,
                        'balance'     => $freshWallet->balance,
                    ]);
                    continue;
                }

                $this->savingsService->fund(
                    user:   $user,
                    goalId: $goal->id,
                    amount: $saveAmount
                );

                Log::info("CheckSavingsAutoDebit — auto-debit on deposit successful", [
                    'user_id'     => $user->id,
                    'goal_id'     => $goal->id,
                    'goal_title'  => $goal->title,
                    'save_amount' => $saveAmount,
                ]);

            } catch (\Exception $e) {
                // Auto-save failure is non-fatal — notify user and move on
                Log::warning("CheckSavingsAutoDebit — auto-debit failed for goal {$goal->id}: " . $e->getMessage());

                $this->notificationService->createInApp($user, [
                    'title'   => 'Auto-Save Failed',
                    'message' => "Auto-save of ₦" . number_format($goal->auto_save_amount, 2) .
                                 " to \"{$goal->title}\" could not be completed. Please check your balance.",
                    'type'    => 'savings',
                    'metadata' => [
                        'goal_id'    => $goal->id,
                        'goal_title' => $goal->title,
                    ],
                ]);
            }
        }
    }

    // -----------------------------------------------
    // HANDLE MoneyTransferred
    //
    // After a transfer is received, check if recipient
    // has auto-save on deposit goals
    // -----------------------------------------------

    public function handleMoneyTransferred(MoneyTransferred $event): void
    {
        $recipient = $event->recipient;

        $autoSaveGoals = SavingsGoal::where('user_id', $recipient->id)
            ->where('auto_save', true)
            ->where('auto_save_frequency', 'on_deposit')
            ->where('is_completed', false)
            ->get();

        if ($autoSaveGoals->isEmpty()) {
            return;
        }

        foreach ($autoSaveGoals as $goal) {
            try {
                $freshWallet = $recipient->wallet->fresh();

                if ($freshWallet->balance < $goal->auto_save_amount) {
                    continue;
                }

                $this->savingsService->fund(
                    user:   $recipient,
                    goalId: $goal->id,
                    amount: $goal->auto_save_amount
                );

                Log::info("CheckSavingsAutoDebit — auto-debit on received transfer successful", [
                    'recipient_id' => $recipient->id,
                    'goal_id'      => $goal->id,
                    'save_amount'  => $goal->auto_save_amount,
                ]);

            } catch (\Exception $e) {
                Log::warning("CheckSavingsAutoDebit — failed on transfer received for goal {$goal->id}: " . $e->getMessage());
            }
        }
    }

    // -----------------------------------------------
    // FAILED
    // -----------------------------------------------

    public function failed(mixed $event, \Throwable $exception): void
    {
        Log::error("CheckSavingsAutoDebit listener permanently failed", [
            'error' => $exception->getMessage(),
        ]);
    }
}