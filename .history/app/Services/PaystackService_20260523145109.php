<?php

namespace App\Services;

use App\Models\User;
use App\Models\Wallet;
use App\Models\Transaction;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Exception;

class PaystackService
{
    private string $secretKey;
    private string $baseUrl;

    public function __construct(
        private WalletService $walletService,
        private TransactionService $transactionService,
        private NotificationService $notificationService,
    ) {
        $this->secretKey = config('paystack.secretKey');
        $this->baseUrl   = config('paystack.paymentUrl');
    }

    // -----------------------------------------------
    // INITIATE WALLET FUNDING
    // Step 1: Create Paystack payment link
    // -----------------------------------------------

    public function initiateWalletFunding(User $user, float $amount): array
    {
        if ($amount < 100) {
            throw new Exception('Minimum funding amount is ₦100.');
        }

        if ($amount > 5000000) {
            throw new Exception('Maximum single funding amount is ₦5,000,000.');
        }

        $reference = 'WF-' . strtoupper(Str::random(12));

        $response = Http::withToken($this->secretKey)
            ->post("{$this->baseUrl}/transaction/initialize", [
                'email'     => $user->email,
                'amount'    => $amount * 100, // Paystack uses kobo
                'reference' => $reference,
                'currency'  => 'NGN',
                'metadata'  => [
                    'user_id'      => $user->id,
                    'wallet_id'    => $user->wallet->id,
                    'action'       => 'wallet_funding',
                    'custom_fields' => [
                        [
                            'display_name' => 'Customer Name',
                            'variable_name' => 'customer_name',
                            'value'         => $user->name,
                        ],
                    ],
                ],
                'callback_url' => config('app.url') . '/payment/verify',
            ]);

        if (!$response->successful() || !$response->json('status')) {
            AuditLog::record(
                'payment.initiate_failed',
                $user->id,
                'Failed to initialize Paystack payment',
                ['amount' => $amount, 'error' => $response->json('message')]
            );
            throw new Exception('Payment initialization failed: ' . $response->json('message'));
        }

        $data = $response->json('data');

        // Create a PENDING transaction to track this payment
        $wallet = $user->wallet;
        $this->transactionService->createRecord($wallet, [
            'sender_id'         => $user->id,
            'type'              => 'deposit',
            'amount'            => $amount,
            'fee'               => 0,
            'balance_before'    => $wallet->balance,
            'balance_after'     => $wallet->balance, // unchanged until confirmed
            'status'            => 'pending',
            'gateway'           => 'paystack',
            'gateway_reference' => $reference,
            'description'       => 'Wallet funding via Paystack',
            'metadata'          => [
                'paystack_access_code' => $data['access_code'],
                'category'             => 'deposit',
            ],
        ]);

        AuditLog::record(
            'payment.initiated',
            $user->id,
            "Paystack funding initiated: ₦{$amount}",
            ['reference' => $reference]
        );

        return [
            'reference'    => $reference,
            'access_code'  => $data['access_code'],
            'payment_url'  => $data['authorization_url'],
            'amount'       => $amount,
        ];
    }

    // -----------------------------------------------
    // VERIFY PAYMENT
    // Called after redirect from Paystack
    // -----------------------------------------------

    public function verifyPayment(string $reference): array
    {
        $response = Http::withToken($this->secretKey)
            ->get("{$this->baseUrl}/transaction/verify/{$reference}");

        if (!$response->successful()) {
            throw new Exception('Could not verify payment at this time.');
        }

        $data   = $response->json('data');
        $status = $data['status'] ?? 'failed';

        $transaction = Transaction::where('gateway_reference', $reference)
            ->where('gateway', 'paystack')
            ->first();

        if (!$transaction) {
            throw new Exception('Transaction record not found.');
        }

        if ($transaction->status === 'success') {
            return [
                'message'     => 'Payment already processed.',
                'transaction' => $transaction,
                'already_done' => true,
            ];
        }

        if ($status !== 'success') {
            $this->transactionService->updateStatus($transaction, 'failed', [
                'paystack_status' => $status,
                'failure_reason'  => $data['gateway_response'] ?? 'Payment failed',
            ]);

            throw new Exception('Payment was not successful: ' . ($data['gateway_response'] ?? 'Unknown error'));
        }

        // Amount paid in kobo → naira
        $amountPaid = $data['amount'] / 100;

        // Confirm amount matches
        if (abs($amountPaid - $transaction->amount) > 1) {
            throw new Exception('Payment amount mismatch. Contact support.');
        }

        // Credit wallet
        $wallet = $transaction->wallet;
        $balanceBefore = $wallet->balance;

        $this->walletService->creditWallet(
            $wallet,
            $amountPaid,
            'Wallet funded via Paystack',
            ['paystack_reference' => $reference]
        );

        $wallet->refresh();

        // Update transaction record
        $transaction->update([
            'status'       => 'success',
            'balance_before' => $balanceBefore,
            'balance_after'  => $wallet->balance,
            'metadata'     => array_merge($transaction->metadata ?? [], [
                'paystack_transaction_id' => $data['id'],
                'channel'                 => $data['channel'],
                'paid_at'                 => $data['paid_at'],
            ]),
        ]);

        // Notify user
        $user = $transaction->wallet->user;
        $this->notificationService->sendFundingNotification($user, $amountPaid, $transaction);

        AuditLog::record(
            'payment.verified',
            $user->id,
            "Wallet funded ₦{$amountPaid} via Paystack",
            ['reference' => $reference]
        );

        return [
            'message'      => 'Wallet funded successfully.',
            'amount'       => $amountPaid,
            'transaction'  => $transaction->fresh(),
            'already_done' => false,
        ];
    }

    // -----------------------------------------------
    // HANDLE WEBHOOK
    // Called by Paystack server (not user)
    // Signature must be verified first
    // -----------------------------------------------

    public function handleWebhook(array $payload): void
    {
        $event = $payload['event'] ?? null;

        match ($event) {
            'charge.success' => $this->handleChargeSuccess($payload['data']),
            'transfer.success' => $this->handleTransferSuccess($payload['data']),
            'transfer.failed'  => $this->handleTransferFailed($payload['data']),
            'transfer.reversed' => $this->handleTransferReversed($payload['data']),
            default => \Log::info("Unhandled Paystack webhook event: {$event}"),
        };
    }

    private function handleChargeSuccess(array $data): void
    {
        $reference = $data['reference'];

        $transaction = Transaction::where('gateway_reference', $reference)
            ->where('status', 'pending')
            ->first();

        if (!$transaction) return; // Already processed or not found

        $amountPaid = $data['amount'] / 100;

        DB::transaction(function () use ($transaction, $amountPaid, $data) {
            $wallet        = $transaction->wallet;
            $balanceBefore = $wallet->balance;

            $this->walletService->creditWallet($wallet, $amountPaid);
            $wallet->refresh();

            $transaction->update([
                'status'         => 'success',
                'balance_before' => $balanceBefore,
                'balance_after'  => $wallet->balance,
                'metadata'       => array_merge($transaction->metadata ?? [], [
                    'paystack_id' => $data['id'],
                    'channel'     => $data['channel'],
                    'via'         => 'webhook',
                ]),
            ]);
        });

        AuditLog::record(
            'webhook.charge_success',
            $transaction->wallet->user_id,
            "Webhook: wallet funded ₦{$amountPaid}",
            ['reference' => $reference]
        );
    }

    private function handleTransferSuccess(array $data): void
    {
        $reference = $data['reference'] ?? null;
        if (!$reference) return;

        Transaction::where('gateway_reference', $reference)
            ->where('type', 'withdrawal')
            ->update(['status' => 'success']);

        AuditLog::record(
            'webhook.transfer_success',
            null,
            "Webhook: withdrawal transfer successful",
            ['reference' => $reference]
        );
    }

    private function handleTransferFailed(array $data): void
    {
        $reference = $data['reference'] ?? null;
        if (!$reference) return;

        $transaction = Transaction::where('gateway_reference', $reference)
            ->where('type', 'withdrawal')
            ->where('status', 'processing')
            ->first();

        if (!$transaction) return;

        // Refund the deducted amount back to wallet
        DB::transaction(function () use ($transaction, $data) {
            $wallet = $transaction->wallet;

            $this->walletService->creditWallet(
                $wallet,
                $transaction->amount + $transaction->fee,
                'Withdrawal failed — refund',
                ['reason' => $data['reason'] ?? 'Transfer failed']
            );

            $transaction->update(['status' => 'failed']);
        });

        AuditLog::record(
            'webhook.transfer_failed',
            $transaction->wallet->user_id,
            "Webhook: withdrawal failed, refunded ₦{$transaction->amount}",
            ['reference' => $reference]
        );
    }

    private function handleTransferReversed(array $data): void
    {
        $reference = $data['reference'] ?? null;
        if (!$reference) return;

        Transaction::where('gateway_reference', $reference)
            ->update(['status' => 'reversed']);

        AuditLog::record(
            'webhook.transfer_reversed',
            null,
            "Webhook: transfer reversed",
            ['reference' => $reference]
        );
    }

    // -----------------------------------------------
    // INITIATE WITHDRAWAL (Transfer to Bank)
    // -----------------------------------------------

    public function initiateWithdrawal(
        User $user,
        float $amount,
        string $accountNumber,
        string $bankCode,
        string $accountName
    ): array {
        $wallet = $user->wallet;

        $this->walletService->validateTransaction($wallet, $amount, 'withdrawal');

        $reference = 'WD-' . strtoupper(Str::random(12));

        // Step 1: Create transfer recipient on Paystack
        $recipientResponse = Http::withToken($this->secretKey)
            ->post("{$this->baseUrl}/transferrecipient", [
                'type'           => 'nuban',
                'name'           => $accountName,
                'account_number' => $accountNumber,
                'bank_code'      => $bankCode,
                'currency'       => 'NGN',
            ]);

        if (!$recipientResponse->successful() || !$recipientResponse->json('status')) {
            throw new Exception('Could not create transfer recipient: ' . $recipientResponse->json('message'));
        }

        $recipientCode = $recipientResponse->json('data.recipient_code');

        // Step 2: Debit wallet first
        $balanceBefore = $wallet->balance;
        $this->walletService->debitWallet($wallet, $amount, 'Withdrawal');
        $wallet->refresh();

        // Step 3: Record pending transaction
        $transaction = $this->transactionService->createRecord($wallet, [
            'sender_id'         => $user->id,
            'type'              => 'withdrawal',
            'amount'            => $amount,
            'fee'               => 0,
            'balance_before'    => $balanceBefore,
            'balance_after'     => $wallet->balance,
            'status'            => 'processing',
            'gateway'           => 'paystack',
            'gateway_reference' => $reference,
            'description'       => "Withdrawal to {$accountName}",
            'metadata'          => [
                'account_number' => $accountNumber,
                'account_name'   => $accountName,
                'bank_code'      => $bankCode,
                'recipient_code' => $recipientCode,
            ],
        ]);

        // Step 4: Initiate Paystack transfer
        $transferResponse = Http::withToken($this->secretKey)
            ->post("{$this->baseUrl}/transfer", [
                'source'    => 'balance',
                'amount'    => $amount * 100,
                'recipient' => $recipientCode,
                'reason'    => "Withdrawal by {$user->name}",
                'reference' => $reference,
            ]);

        if (!$transferResponse->successful() || !$transferResponse->json('status')) {
            // Reverse wallet debit if Paystack call fails
            $this->walletService->creditWallet($wallet, $amount, 'Withdrawal initiation failed — refund');
            $transaction->update(['status' => 'failed']);
            throw new Exception('Withdrawal failed: ' . $transferResponse->json('message'));
        }

        AuditLog::record(
            'withdrawal.initiated',
            $user->id,
            "Withdrawal of ₦{$amount} initiated to {$accountName}",
            ['reference' => $reference]
        );

        return [
            'message'     => 'Withdrawal initiated. It will be processed within minutes.',
            'reference'   => $reference,
            'amount'      => $amount,
            'transaction' => $transaction,
        ];
    }

    // -----------------------------------------------
    // GET LIST OF BANKS
    // -----------------------------------------------

    public function getBanks(): array
    {
        $response = Http::withToken($this->secretKey)
            ->get("{$this->baseUrl}/bank?country=nigeria&per_page=100");

        if (!$response->successful()) {
            throw new Exception('Could not fetch bank list.');
        }

        return $response->json('data');
    }

    // -----------------------------------------------
    // RESOLVE ACCOUNT NUMBER
    // -----------------------------------------------

    public function resolveAccount(string $accountNumber, string $bankCode): array
    {
        $response = Http::withToken($this->secretKey)
            ->get("{$this->baseUrl}/bank/resolve", [
                'account_number' => $accountNumber,
                'bank_code'      => $bankCode,
            ]);

        if (!$response->successful() || !$response->json('status')) {
            throw new Exception('Could not resolve account. Check the details and try again.');
        }

        return $response->json('data');
    }

    // -----------------------------------------------
    // VERIFY WEBHOOK SIGNATURE
    // Called in middleware before processing webhook
    // -----------------------------------------------

    public function verifyWebhookSignature(string $payload, string $signature): bool
    {
        $expectedSignature = hash_hmac('sha512', $payload, $this->secretKey);
        return hash_equals($expectedSignature, $signature);
    }
}