<?php

namespace App\Jobs;

use App\Models\Transaction;
use App\Models\User;
use App\Services\WalletService;
use App\Services\NotificationService;
use App\Models\AuditLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessWithdrawal implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public array $backoff = [15, 60, 180];
    public int $timeout = 60;

    public function __construct(
        private array $payload
    ) {}

    public function middleware(): array
    {
        return [
            new WithoutOverlapping($this->payload['reference'])
        ];
    }

    // -----------------------------------------------
    // HANDLE
    // Routes to the correct handler based on status
    // -----------------------------------------------

    public function handle(
        WalletService $walletService,
        NotificationService $notificationService,
    ): void {
        $reference = $this->payload['reference'];
        $status    = $this->payload['status'];  // success | failed | reversed
        $data      = $this->payload['data'];

        Log::info("ProcessWithdrawal started", [
            'reference' => $reference,
            'status'    => $status,
        ]);

        // Find the pending withdrawal transaction
        $transaction = Transaction::where('gateway_reference', $reference)
            ->where('type', 'withdrawal')
            ->whereIn('status', ['pending', 'processing'])
            ->first();

        if (!$transaction) {
            Log::warning("ProcessWithdrawal — no matching pending transaction for ref: {$reference}");
            return;
        }

        $user = User::find($transaction->sender_id);

        if (!$user) {
            Log::error("ProcessWithdrawal — user not found for transaction {$transaction->id}");
            return;
        }

        match ($status) {
            'success'  => $this->handleSuccess($transaction, $user, $notificationService),
            'failed'   => $this->handleFailed($transaction, $user, $walletService, $notificationService),
            'reversed' => $this->handleReversed($transaction, $user, $walletService, $notificationService),
            default    => Log::warning("ProcessWithdrawal — unknown status: {$status}"),
        };
    }

    // -----------------------------------------------
    // WITHDRAWAL SUCCESS
    // Mark as success, nothing to reverse
    // -----------------------------------------------

    private function handleSuccess(
        Transaction $transaction,
        User $user,
        NotificationService $notificationService,
    ): void {
        $transaction->update(['status' => 'success']);

        $notificationService->sendWithdrawalNotification(
            $user,
            $transaction->amount,
            'success'
        );

        AuditLog::record(
            'wallet.withdrawal_success',
            $user->id,
            "Withdrawal of ₦{$transaction->amount} confirmed — ref: {$transaction->gateway_reference}"
        );

        Log::info("ProcessWithdrawal — success", [
            'user_id'   => $user->id,
            'amount'    => $transaction->amount,
            'reference' => $transaction->gateway_reference,
        ]);
    }

    // -----------------------------------------------
    // WITHDRAWAL FAILED
    // Mark as failed + reverse debit back to wallet
    // -----------------------------------------------

    private function handleFailed(
        Transaction $transaction,
        User $user,
        WalletService $walletService,
        NotificationService $notificationService,
    ): void {
        DB::transaction(function () use ($transaction, $user, $walletService) {
            $wallet        = $user->wallet;
            $balanceBefore = $wallet->balance;

            // Reverse the debit — return money to wallet
            $walletService->creditWallet(
                $wallet,
                $transaction->amount,
                "Withdrawal reversal — failed"
            );

            $wallet->refresh();

            // Update original transaction to failed
            $transaction->update(['status' => 'failed']);

            // Create a reversal record for auditability
            Transaction::create([
                'reference'         => \Illuminate\Support\Str::uuid(),
                'idempotency_key'   => 'reversal_' . $transaction->gateway_reference,
                'receiver_id'       => $user->id,
                'wallet_id'         => $wallet->id,
                'type'              => 'reversal',
                'amount'            => $transaction->amount,
                'fee'               => 0,
                'balance_before'    => $balanceBefore,
                'balance_after'     => $wallet->balance,
                'status'            => 'success',
                'gateway'           => 'paystack',
                'gateway_reference' => 'reversal_' . $transaction->gateway_reference,
                'description'       => "Reversal: failed withdrawal of ₦" . number_format($transaction->amount, 2),
                'metadata'          => [
                    'original_transaction_id' => $transaction->id,
                    'category'                => 'reversal',
                ],
            ]);
        });

        $notificationService->sendWithdrawalNotification(
            $user,
            $transaction->amount,
            'failed'
        );

        AuditLog::record(
            'wallet.withdrawal_failed',
            $user->id,
            "Withdrawal of ₦{$transaction->amount} failed — amount reversed to wallet"
        );

        Log::warning("ProcessWithdrawal — failed and reversed", [
            'user_id'   => $user->id,
            'amount'    => $transaction->amount,
            'reference' => $transaction->gateway_reference,
        ]);
    }

    // -----------------------------------------------
    // WITHDRAWAL REVERSED BY PAYSTACK
    // Same as failed — reverse the debit
    // -----------------------------------------------

    private function handleReversed(
        Transaction $transaction,
        User $user,
        WalletService $walletService,
        NotificationService $notificationService,
    ): void {
        DB::transaction(function () use ($transaction, $user, $walletService) {
            $wallet        = $user->wallet;
            $balanceBefore = $wallet->balance;

            $walletService->creditWallet(
                $wallet,
                $transaction->amount,
                "Withdrawal reversed by Paystack"
            );

            $wallet->refresh();

            $transaction->update(['status' => 'reversed']);

            Transaction::create([
                'reference'         => \Illuminate\Support\Str::uuid(),
                'idempotency_key'   => 'reversed_' . $transaction->gateway_reference,
                'receiver_id'       => $user->id,
                'wallet_id'         => $wallet->id,
                'type'              => 'reversal',
                'amount'            => $transaction->amount,
                'fee'               => 0,
                'balance_before'    => $balanceBefore,
                'balance_after'     => $wallet->balance,
                'status'            => 'success',
                'gateway'           => 'paystack',
                'gateway_reference' => 'reversed_' . $transaction->gateway_reference,
                'description'       => "Paystack reversal: ₦" . number_format($transaction->amount, 2),
                'metadata'          => [
                    'original_transaction_id' => $transaction->id,
                    'category'                => 'reversal',
                ],
            ]);
        });

        $notificationService->sendWithdrawalNotification(
            $user,
            $transaction->amount,
            'reversed'
        );

        AuditLog::record(
            'wallet.withdrawal_reversed',
            $user->id,
            "Withdrawal of ₦{$transaction->amount} reversed by Paystack — amount returned to wallet"
        );

        Log::warning("ProcessWithdrawal — reversed by Paystack", [
            'user_id'   => $user->id,
            'amount'    => $transaction->amount,
            'reference' => $transaction->gateway_reference,
        ]);
    }

    // -----------------------------------------------
    // FAILED — all retries exhausted
    // -----------------------------------------------

    public function failed(\Throwable $exception): void
    {
        Log::critical("ProcessWithdrawal permanently failed", [
            'reference' => $this->payload['reference'],
            'status'    => $this->payload['status'],
            'error'     => $exception->getMessage(),
        ]);

        if (app()->bound('sentry')) {
            \Sentry\captureException($exception);
        }
    }
}