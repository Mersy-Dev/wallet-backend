<?php

namespace App\Services;

use App\Models\User;
use App\Models\Transaction;
use App\Models\AuditLog;
use App\Events\MoneyTransferred;
use Illuminate\Support\Facades\DB;
use Exception;

class TransferService
{
    public function __construct(
        private WalletService $walletService,
        private TransactionService $transactionService,
        private NotificationService $notificationService,
        private BudgetService $budgetService,
    ) {}

    // -----------------------------------------------
    // SEND MONEY
    // The most critical function in the entire system
    // Everything is wrapped in a DB transaction
    // -----------------------------------------------

    public function send(
        User $sender,
        User $receiver,
        float $amount,
        string $description = '',
        string $idempotencyKey = ''
    ): array {
        // 1. Block sending to yourself
        if ($sender->id === $receiver->id) {
            throw new Exception('You cannot send money to yourself.');
        }

        // 2. Check idempotency — prevent duplicate transfers
        if ($idempotencyKey && $this->transactionService->isDuplicate($idempotencyKey)) {
            $existing = $this->transactionService->findByIdempotencyKey($idempotencyKey);
            return [
                'message'     => 'Duplicate request. Transaction already processed.',
                'transaction' => $existing,
                'duplicate'   => true,
            ];
        }

        $senderWallet   = $sender->wallet;
        $receiverWallet = $receiver->wallet;

        if (!$senderWallet || !$receiverWallet) {
            throw new Exception('Wallet not found for one of the users.');
        }

        // 3. Validate all business rules
        $this->walletService->validateTransaction($senderWallet, $amount, 'transfer');

        // 4. Calculate fee (currently 0, can be changed)
        $fee   = $this->calculateFee($amount);
        $total = $amount + $fee;

        // Re-check balance including fee
        if (!$senderWallet->hasSufficientBalance($total)) {
            throw new Exception("Insufficient balance. You need ₦" . number_format($total, 2) . " (including fee).");
        }

        // 5. Execute inside DB transaction — atomic operation
        $result = DB::transaction(function () use (
            $sender, $receiver, $senderWallet, $receiverWallet,
            $amount, $fee, $total, $description, $idempotencyKey
        ) {
            // Capture balance snapshots before movement
            $senderBalanceBefore   = $senderWallet->balance;
            $receiverBalanceBefore = $receiverWallet->balance;

            // Debit sender
            $this->walletService->debitWallet($senderWallet, $total, 'Transfer out');
            $senderWallet->refresh();

            // Credit receiver
            $this->walletService->creditWallet($receiverWallet, $amount, 'Transfer in');
            $receiverWallet->refresh();

            // Record DEBIT transaction (sender side)
            $debitTx = $this->transactionService->createRecord($senderWallet, [
                'sender_id'       => $sender->id,
                'receiver_id'     => $receiver->id,
                'type'            => 'transfer',
                'amount'          => $amount,
                'fee'             => $fee,
                'balance_before'  => $senderBalanceBefore,
                'balance_after'   => $senderWallet->balance,
                'status'          => 'success',
                'gateway'         => 'internal',
                'description'     => $description ?: "Transfer to {$receiver->name}",
                'idempotency_key' => $idempotencyKey ?: null,
                'metadata'        => [
                    'receiver_name'  => $receiver->name,
                    'receiver_email' => $receiver->email,
                    'category'       => 'transfer',
                ],
            ]);

            // Record CREDIT transaction (receiver side)
            $creditTx = $this->transactionService->createRecord($receiverWallet, [
                'sender_id'      => $sender->id,
                'receiver_id'    => $receiver->id,
                'type'           => 'transfer',
                'amount'         => $amount,
                'fee'            => 0,
                'balance_before' => $receiverBalanceBefore,
                'balance_after'  => $receiverWallet->balance,
                'status'         => 'success',
                'gateway'        => 'internal',
                'description'    => $description ?: "Transfer from {$sender->name}",
                'metadata'       => [
                    'sender_name'  => $sender->name,
                    'sender_email' => $sender->email,
                    'category'     => 'transfer',
                ],
            ]);

            return [
                'debit_transaction'  => $debitTx,
                'credit_transaction' => $creditTx,
                'amount'             => $amount,
                'fee'                => $fee,
            ];
        });

        // 6. Post-transfer side effects (outside DB transaction, non-critical)
        try {
            // Update sender's budget tracker
            $this->budgetService->trackSpending($sender, $amount, 'transfer');

            // Send notifications to both parties
            $this->notificationService->sendTransferNotification(
                $sender, $receiver, $amount, $result['debit_transaction']
            );

            // Broadcast real-time balance update
          
event(new MoneyTransferred(
    sender:             $sender,
    recipient:          $receiver,           // renamed from $receiver to $recipient
    debitTransaction:   $debitTx,
    creditTransaction:  $creditTx,
    amount:             $amount,
    senderNewBalance:   $senderWallet->balance,
    recipientNewBalance: $receiverWallet->balance,
));

            // Audit
            AuditLog::record(
                'transfer.sent',
                $sender->id,
                "Sent ₦{$amount} to {$receiver->name}",
                ['transaction_ref' => $result['debit_transaction']->reference]
            );
        } catch (Exception $e) {
            // Side effects failing should NOT roll back the transfer
            // Just log the error
            \Log::warning('Post-transfer side effect failed: ' . $e->getMessage());
        }

        return [
            'message'     => 'Transfer successful.',
            'transaction' => $result['debit_transaction'],
            'amount'      => $amount,
            'fee'         => $fee,
            'duplicate'   => false,
        ];
    }

    // -----------------------------------------------
    // FIND RECIPIENT BY EMAIL OR PHONE
    // -----------------------------------------------

    public function findRecipient(string $identifier): User
    {
        $user = User::where('email', $identifier)
            ->orWhere('phone', $identifier)
            ->first();

        if (!$user) {
            throw new Exception('User not found. Check the email or phone number.');
        }

        if (!$user->is_active) {
            throw new Exception('This account is inactive.');
        }

        if (!$user->wallet) {
            throw new Exception('Recipient does not have a wallet.');
        }

        return $user;
    }

    // -----------------------------------------------
    // CALCULATE TRANSFER FEE
    // Currently 0 — update this to add fees later
    // -----------------------------------------------

    private function calculateFee(float $amount): float
    {
        $feePercentage = config('wallet.transaction_fee_percentage', 0);

        if ($feePercentage <= 0) {
            return 0.00;
        }

        $fee = ($amount * $feePercentage) / 100;

        // Cap fee at ₦100
        return min($fee, 100.00);
    }

    // -----------------------------------------------
    // REVERSE TRANSFER
    // Admin use — refund a failed/disputed transfer
    // -----------------------------------------------

    public function reverse(Transaction $transaction, string $reason): Transaction
    {
        if ($transaction->status === 'reversed') {
            throw new Exception('Transaction has already been reversed.');
        }

        if ($transaction->type !== 'transfer') {
            throw new Exception('Only transfer transactions can be reversed.');
        }

        $sender   = User::find($transaction->sender_id);
        $receiver = User::find($transaction->receiver_id);

        DB::transaction(function () use ($transaction, $sender, $receiver, $reason) {
            // Debit receiver
            $this->walletService->debitWallet(
                $receiver->wallet,
                $transaction->amount,
                'Transfer reversal'
            );

            // Credit sender
            $this->walletService->creditWallet(
                $sender->wallet,
                $transaction->amount + $transaction->fee,
                'Transfer reversal'
            );

            // Mark original transaction as reversed
            $transaction->update(['status' => 'reversed']);

            // Create reversal record
            $this->transactionService->createRecord($sender->wallet, [
                'sender_id'      => $receiver->id,
                'receiver_id'    => $sender->id,
                'type'           => 'reversal',
                'amount'         => $transaction->amount,
                'fee'            => 0,
                'balance_before' => $sender->wallet->balance - $transaction->amount,
                'balance_after'  => $sender->wallet->balance,
                'status'         => 'success',
                'gateway'        => 'internal',
                'description'    => "Reversal: {$reason}",
                'metadata'       => [
                    'original_transaction' => $transaction->reference,
                    'reason'               => $reason,
                ],
            ]);
        });

        AuditLog::record(
            'transfer.reversed',
            $sender->id,
            "Transfer of ₦{$transaction->amount} reversed. Reason: {$reason}",
            ['transaction_ref' => $transaction->reference]
        );

        return $transaction->fresh();
    }
}   