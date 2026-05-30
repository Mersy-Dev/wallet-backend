<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\Transaction;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendTransactionNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Notifications are best-effort — 2 retries is enough.
     * A missed notification is far less critical than a missed credit.
     */
    public int $tries   = 2;
    public array $backoff = [10, 30];
    public int $timeout = 30;

    public function __construct(
        private int    $transactionId,
        private string $notificationType,  // funded | transfer_sent | transfer_received | withdrawal | bill_paid
        private ?int   $recipientUserId = null,
    ) {}

    // -----------------------------------------------
    // HANDLE
    // -----------------------------------------------

    public function handle(NotificationService $notificationService): void
    {
        $transaction = Transaction::find($this->transactionId);

        if (!$transaction) {
            Log::warning("SendTransactionNotification — transaction {$this->transactionId} not found.");
            return;
        }

        Log::info("SendTransactionNotification — processing", [
            'transaction_id'    => $this->transactionId,
            'notification_type' => $this->notificationType,
        ]);

        match ($this->notificationType) {
            'funded'              => $this->notifyFunded($transaction, $notificationService),
            'transfer_sent'       => $this->notifyTransferSent($transaction, $notificationService),
            'transfer_received'   => $this->notifyTransferReceived($transaction, $notificationService),
            'withdrawal'          => $this->notifyWithdrawal($transaction, $notificationService),
            'bill_paid'           => $this->notifyBillPaid($transaction, $notificationService),
            'savings_funded'      => $this->notifySavingsFunded($transaction, $notificationService),
            default               => Log::warning("SendTransactionNotification — unknown type: {$this->notificationType}"),
        };
    }

    // -----------------------------------------------
    // WALLET FUNDED
    // -----------------------------------------------

    private function notifyFunded(
        Transaction $transaction,
        NotificationService $notificationService,
    ): void {
        $user = User::find($transaction->receiver_id);
        if (!$user) return;

        $amount = '₦' . number_format($transaction->amount, 2);

        // In-app notification
        $notificationService->createInApp($user, [
            'title'   => '💰 Wallet Funded',
            'message' => "Your wallet has been credited with {$amount}. " .
                         "New balance: ₦" . number_format($transaction->balance_after, 2),
            'type'    => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'amount'         => $transaction->amount,
                'reference'      => $transaction->reference,
            ],
        ]);

        // Push to real-time (Pusher)
        $notificationService->broadcastBalanceUpdate($user, $transaction->balance_after);

        // SMS via Termii
        $notificationService->sendSms(
            $user->phone,
            "Hi {$user->name}, your DigiWallet has been credited with {$amount}. " .
            "Balance: ₦" . number_format($transaction->balance_after, 2) . ". Ref: {$transaction->reference}."
        );

        // Email via Resend
        $notificationService->sendEmail(
            $user,
            'wallet_funded',
            [
                'amount'    => $transaction->amount,
                'balance'   => $transaction->balance_after,
                'reference' => $transaction->reference,
            ]
        );
    }

    // -----------------------------------------------
    // TRANSFER SENT
    // Notify the sender
    // -----------------------------------------------

    private function notifyTransferSent(
        Transaction $transaction,
        NotificationService $notificationService,
    ): void {
        $sender    = User::find($transaction->sender_id);
        $recipient = User::find($transaction->receiver_id);

        if (!$sender || !$recipient) return;

        $amount = '₦' . number_format($transaction->amount, 2);

        $notificationService->createInApp($sender, [
            'title'   => '💸 Transfer Sent',
            'message' => "You sent {$amount} to {$recipient->name}. " .
                         "Balance: ₦" . number_format($transaction->balance_after, 2),
            'type'    => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'recipient_name' => $recipient->name,
                'amount'         => $transaction->amount,
            ],
        ]);

        $notificationService->broadcastBalanceUpdate($sender, $transaction->balance_after);

        $notificationService->sendSms(
            $sender->phone,
            "DigiWallet: You sent {$amount} to {$recipient->name}. " .
            "Balance: ₦" . number_format($transaction->balance_after, 2) . ". Ref: {$transaction->reference}."
        );
    }

    // -----------------------------------------------
    // TRANSFER RECEIVED
    // Notify the recipient
    // -----------------------------------------------

    private function notifyTransferReceived(
        Transaction $transaction,
        NotificationService $notificationService,
    ): void {
        $sender    = User::find($transaction->sender_id);
        $recipient = User::find($this->recipientUserId ?? $transaction->receiver_id);

        if (!$recipient) return;

        $senderName = $sender?->name ?? 'Someone';
        $amount     = '₦' . number_format($transaction->amount, 2);

        $notificationService->createInApp($recipient, [
            'title'   => '🎉 Money Received',
            'message' => "You received {$amount} from {$senderName}. " .
                         "New balance: ₦" . number_format($transaction->balance_after, 2),
            'type'    => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'sender_name'    => $senderName,
                'amount'         => $transaction->amount,
            ],
        ]);

        $notificationService->broadcastBalanceUpdate($recipient, $transaction->balance_after);

        $notificationService->sendSms(
            $recipient->phone,
            "DigiWallet: You received {$amount} from {$senderName}. " .
            "Balance: ₦" . number_format($transaction->balance_after, 2) . ". Ref: {$transaction->reference}."
        );
    }

    // -----------------------------------------------
    // WITHDRAWAL
    // -----------------------------------------------

    private function notifyWithdrawal(
        Transaction $transaction,
        NotificationService $notificationService,
    ): void {
        $user   = User::find($transaction->sender_id);
        if (!$user) return;

        $amount = '₦' . number_format($transaction->amount, 2);
        $status = $transaction->status;

        $messages = [
            'pending'    => "Your withdrawal of {$amount} is being processed.",
            'success'    => "Your withdrawal of {$amount} has been completed successfully.",
            'failed'     => "Your withdrawal of {$amount} failed. The amount has been reversed to your wallet.",
            'reversed'   => "Your withdrawal of {$amount} was reversed by our payment provider. The amount is back in your wallet.",
        ];

        $notificationService->createInApp($user, [
            'title'    => 'Withdrawal ' . ucfirst($status),
            'message'  => $messages[$status] ?? "Withdrawal status: {$status}",
            'type'     => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'amount'         => $transaction->amount,
                'status'         => $status,
            ],
        ]);

        if (in_array($status, ['success', 'failed', 'reversed'])) {
            $notificationService->sendSms(
                $user->phone,
                "DigiWallet: " . ($messages[$status] ?? '') . " Ref: {$transaction->reference}."
            );
        }
    }

    // -----------------------------------------------
    // BILL PAID
    // -----------------------------------------------

    private function notifyBillPaid(
        Transaction $transaction,
        NotificationService $notificationService,
    ): void {
        $user = User::find($transaction->sender_id);
        if (!$user) return;

        $amount   = '₦' . number_format($transaction->amount, 2);
        $category = $transaction->metadata['category'] ?? 'bill';
        $phone    = $transaction->metadata['phone'] ?? '';

        $notificationService->createInApp($user, [
            'title'   => '✅ Bill Payment Successful',
            'message' => "{$amount} " . ucfirst($category) . " payment successful" .
                         ($phone ? " for {$phone}" : '') . ". " .
                         "Balance: ₦" . number_format($transaction->balance_after, 2),
            'type'    => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'amount'         => $transaction->amount,
                'category'       => $category,
            ],
        ]);

        $notificationService->broadcastBalanceUpdate($user, $transaction->balance_after);

        $notificationService->sendSms(
            $user->phone,
            "DigiWallet: {$amount} {$category} payment successful" .
            ($phone ? " for {$phone}" : '') . ". " .
            "Balance: ₦" . number_format($transaction->balance_after, 2) . "."
        );
    }

    // -----------------------------------------------
    // SAVINGS FUNDED
    // -----------------------------------------------

    private function notifySavingsFunded(
        Transaction $transaction,
        NotificationService $notificationService,
    ): void {
        $user = User::find($transaction->sender_id);
        if (!$user) return;

        $amount    = '₦' . number_format($transaction->amount, 2);
        $goalTitle = $transaction->metadata['goal_title'] ?? 'your savings goal';

        $notificationService->createInApp($user, [
            'title'   => '🏦 Savings Updated',
            'message' => "{$amount} saved to \"{$goalTitle}\". " .
                         "Wallet balance: ₦" . number_format($transaction->balance_after, 2),
            'type'    => 'savings',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'goal_id'        => $transaction->metadata['goal_id'] ?? null,
                'amount'         => $transaction->amount,
            ],
        ]);

        $notificationService->broadcastBalanceUpdate($user, $transaction->balance_after);
    }

    // -----------------------------------------------
    // FAILED
    // -----------------------------------------------

    public function failed(\Throwable $exception): void
    {
        Log::error("SendTransactionNotification permanently failed", [
            'transaction_id'    => $this->transactionId,
            'notification_type' => $this->notificationType,
            'error'             => $exception->getMessage(),
        ]);

        // Notification failures are non-critical — log but don't escalate to Sentry
        // unless it becomes frequent (Horizon will surface the failure count)
    }
}