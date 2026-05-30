<?php

namespace App\Jobs;

use App\Models\Transaction;
use App\Services\PaystackService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessWalletFunding implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 60;

    public function __construct(
        public readonly string $reference,
    ) {}

    public function handle(PaystackService $paystackService): void
    {
        try {
            $transaction = Transaction::where('gateway_reference', $this->reference)
                ->where('status', 'pending')
                ->first();

            if (!$transaction) {
                Log::info("ProcessWalletFunding: Transaction not found or already processed.", [
                    'reference' => $this->reference,
                ]);
                return;
            }

            $paystackService->verifyPayment($this->reference);

            Log::info("ProcessWalletFunding: Completed.", ['reference' => $this->reference]);

        } catch (\Exception $e) {
            Log::error("ProcessWalletFunding failed: " . $e->getMessage(), [
                'reference' => $this->reference,
            ]);

            throw $e; // Allow retry
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical("ProcessWalletFunding permanently failed.", [
            'reference' => $this->reference,
            'error'     => $exception->getMessage(),
        ]);
    }
}