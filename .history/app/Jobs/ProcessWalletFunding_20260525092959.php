<!-- <?php

namespace App\Jobs;

use App\Models\User;
use App\Models\Transaction;
use App\Models\AuditLog;
use App\Services\WalletService;
use App\Services\TransactionService;
use App\Services\NotificationService;
use App\Services\ReferralService;
use App\Services\BudgetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessWalletFunding implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Max retry attempts before giving up.
     * Keeps retrying on transient DB/network failures.
     */
    public int $tries = 5;

    /**
     * Backoff in seconds between retries.
     * Exponential: 10s, 30s, 60s, 120s, 300s
     */
    public array $backoff = [10, 30, 60, 120, 300];

    /**
     * Timeout per attempt in seconds.
     */
    public int $timeout = 60;

    public function __construct(
        private array $payload
    ) {}

    // -----------------------------------------------
    // PREVENT OVERLAPPING JOBS FOR SAME REFERENCE
    // If Paystack fires the webhook twice for the same
    // reference, only one job runs at a time.
    // -----------------------------------------------

    public function middleware(): array
    {
        return [
            new WithoutOverlapping($this->payload['reference'])
        ];
    }

    // -----------------------------------------------
    // HANDLE
    // -----------------------------------------------

    public function handle(
        WalletService $walletService,
        TransactionService $transactionService,
        NotificationService $notificationService,
        ReferralService $referralService,
    ): void {
        $reference = $this->payload['reference'];
        $amount    = $this->payload['amount'];
        $email     = $this->payload['email'];
        $metadata  = $this->payload['metadata'] ?? [];

        Log::info("ProcessWalletFunding started", [
            'reference' => $reference,
            'amount'    => $amount,
            'email'     => $email,
        ]);

        // -----------------------------------------------
        // GUARD: Already processed?
        // -----------------------------------------------
        $alreadyProcessed = Transaction::where('gateway_reference', $reference)
            ->where('status', 'success')
            ->exists();

        if ($alreadyProcessed) {
            Log::info("ProcessWalletFunding skipped — reference already processed: {$reference}");
            return;
        }

        // -----------------------------------------------
        // FIND USER
        // -----------------------------------------------
        $user = User::where('email', $email)->first();

        if (!$user) {
            Log::error("ProcessWalletFunding failed — no user found for email: {$email}", [
                'reference' => $reference,
            ]);
            $this->fail(new \Exception("User not found for email: {$email}"));
            return;
        }

        $wallet = $user->wallet;

        if (!$wallet) {
            Log::error("ProcessWalletFunding failed — user {$user->id} has no wallet.");
            $this->fail(new \Exception("Wallet not found for user {$user->id}"));
            return;
        }

        // -----------------------------------------------
        // PROCESS FUNDING IN A DB TRANSACTION
        // -----------------------------------------------
        DB::transaction(function () use (
            $user, $wallet, $amount, $reference,
            $metadata, $walletService, $transactionService
        ) {
            $balanceBefore = $wallet->balance;

            // Credit wallet
            $walletService->creditWallet(
                $wallet,
                $amount,
                "Wallet funded via Paystack"
            );

            $wallet->refresh();

            // Create transaction record
            $transactionService->createRecord($wallet, [
                'receiver_id'       => $user->id,
                'type'              => 'deposit',
                'amount'            => $amount,
                'fee'               => 0,
                'balance_before'    => $balanceBefore,
                'balance_after'     => $wallet->balance,
                'status'            => 'success',
                'gateway'           => 'paystack',
                'gateway_reference' => $reference,
                'description'       => "Wallet funded — ₦" . number_format($amount, 2),
                'metadata'          => array_merge($metadata, [
                    'category' => 'deposit',
                ]),
            ]);
        });

        // -----------------------------------------------
        // POST-FUNDING SIDE EFFECTS (outside DB transaction)
        // -----------------------------------------------

        // 1. Send notification
        $notificationService->sendFundingNotification($user, $amount);

        // 2. Credit referral reward on first-ever transaction
        $isFirstTransaction = Transaction::where('receiver_id', $user->id)
            ->where('type', 'deposit')
            ->where('status', 'success')
            ->count() === 1;

        if ($isFirstTransaction) {
            try {
                $referralService->creditReferralReward($user);
            } catch (\Exception $e) {
                // Non-fatal — referral reward failure must not affect funding
                Log::warning("Referral reward failed for user {$user->id}: " . $e->getMessage());
            }
        }

        // 3. Audit log
        AuditLog::record(
            'wallet.funded',
            $user->id,
            "Wallet funded ₦{$amount} via Paystack — ref: {$reference}"
        );

        Log::info("ProcessWalletFunding completed", [
            'user_id'    => $user->id,
            'amount'     => $amount,
            'reference'  => $reference,
            'new_balance' => $user->wallet->fresh()->balance,
        ]);
    }

    // -----------------------------------------------
    // FAILED — Called after all retries exhausted
    // -----------------------------------------------

    public function failed(\Throwable $exception): void
    {
        Log::critical("ProcessWalletFunding permanently failed", [
            'reference' => $this->payload['reference'],
            'amount'    => $this->payload['amount'],
            'email'     => $this->payload['email'],
            'error'     => $exception->getMessage(),
        ]);

        // At this point, Paystack has confirmed payment but we couldn't
        // credit the wallet. This needs manual intervention.
        // Alert the dev/ops team via Sentry or email.
        if (app()->bound('sentry')) {
            \Sentry\captureException($exception);
        }
    }
} -->