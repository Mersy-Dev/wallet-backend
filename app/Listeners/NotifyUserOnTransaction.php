<?php

namespace App\Listeners;

use App\Events\MoneyTransferred;
use App\Events\WalletFunded;
use App\Events\BudgetLimitApproaching;
use App\Jobs\SendTransactionNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class NotifyUserOnTransaction implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'notifications';
    public int $tries    = 2;
    public array $backoff = [5, 15];

    // -----------------------------------------------
    // HANDLE WalletFunded
    // Notify the user their wallet was credited
    // -----------------------------------------------

    public function handleWalletFunded(WalletFunded $event): void
    {
        SendTransactionNotification::dispatch(
            transactionId:    $event->transaction->id,
            notificationType: 'funded',
        )->onQueue('notifications');

        Log::info("NotifyUserOnTransaction — queued 'funded' notification", [
            'user_id'        => $event->user->id,
            'transaction_id' => $event->transaction->id,
        ]);
    }

    // -----------------------------------------------
    // HANDLE MoneyTransferred
    // Notify BOTH sender and recipient
    // -----------------------------------------------

    public function handleMoneyTransferred(MoneyTransferred $event): void
    {
        // Notify sender (debit side)
        SendTransactionNotification::dispatch(
            transactionId:    $event->debitTransaction->id,
            notificationType: 'transfer_sent',
        )->onQueue('notifications');

        // Notify recipient (credit side)
        SendTransactionNotification::dispatch(
            transactionId:    $event->creditTransaction->id,
            notificationType: 'transfer_received',
            recipientUserId:  $event->recipient->id,
        )->onQueue('notifications');

        Log::info("NotifyUserOnTransaction — queued transfer notifications", [
            'sender_id'    => $event->sender->id,
            'recipient_id' => $event->recipient->id,
            'amount'       => $event->amount,
        ]);
    }

    // -----------------------------------------------
    // HANDLE BudgetLimitApproaching
    // Send an urgent in-app + push notification
    // -----------------------------------------------

    public function handleBudgetLimitApproaching(BudgetLimitApproaching $event): void
    {
        $user    = $event->user;
        $budget  = $event->budget;
        $pct     = $event->spentPercentage;
        $exceeded = $event->isExceeded;

        $title = $exceeded
            ? "🚨 Budget Exceeded: {$budget->title}"
            : "⚠️ Budget Alert: {$budget->title}";

        $message = $exceeded
            ? "You've exceeded your \"{$budget->title}\" budget by ₦" .
              number_format($budget->spent_amount - $budget->amount_limit, 2) . "."
            : "You've used {$pct}% of your \"{$budget->title}\" budget. " .
              "₦" . number_format(max(0, $budget->amount_limit - $budget->spent_amount), 2) . " remaining.";

        // In-app notification — direct (not through a job, this is already queued)
        \App\Models\UserNotification::create([
            'user_id'  => $user->id,
            'title'    => $title,
            'message'  => $message,
            'type'     => 'budget_alert',
            'is_read'  => false,
            'metadata' => [
                'budget_id'        => $budget->id,
                'budget_title'     => $budget->title,
                'spent_percentage' => $pct,
                'is_exceeded'      => $exceeded,
            ],
        ]);

        Log::info("NotifyUserOnTransaction — budget alert sent", [
            'user_id'   => $user->id,
            'budget_id' => $budget->id,
            'pct'       => $pct,
            'exceeded'  => $exceeded,
        ]);
    }

    // -----------------------------------------------
    // FAILED
    // -----------------------------------------------

    public function failed(mixed $event, \Throwable $exception): void
    {
        Log::error("NotifyUserOnTransaction listener failed", [
            'error' => $exception->getMessage(),
        ]);
    }
}