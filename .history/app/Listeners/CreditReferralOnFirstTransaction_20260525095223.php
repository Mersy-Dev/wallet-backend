<?php

namespace App\Listeners;

use App\Events\MoneyTransferred;
use App\Models\Referral;
use App\Services\ReferralService;
use App\Models\Transaction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class CreditReferralOnFirstTransaction implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue  = 'default';
    public int $tries     = 3;
    public array $backoff = [10, 30];

    public function __construct(
        private ReferralService $referralService,
    ) {}

    // -----------------------------------------------
    // HANDLE MoneyTransferred
    // Credit referral reward on sender's first ever transaction
    // -----------------------------------------------

    public function handle(MoneyTransferred $event): void
    {
        $sender = $event->sender;

        // Count ONLY successful outgoing transactions for this user
        $transactionCount = Transaction::where('sender_id', $sender->id)
            ->where('status', 'success')
            ->count();

        // Only trigger on first transaction
        if ($transactionCount !== 1) return;

        // Check if a pending referral reward exists
        $hasPendingReferral = Referral::where('referred_id', $sender->id)
            ->where('reward_status', 'pending')
            ->exists();

        if (!$hasPendingReferral) return;

        try {
            $this->referralService->creditReferralReward($sender);

            Log::info("CreditReferralOnFirstTransaction — referral reward credited", [
                'user_id' => $sender->id,
            ]);
        } catch (\Exception $e) {
            Log::error("CreditReferralOnFirstTransaction failed: " . $e->getMessage(), [
                'user_id' => $sender->id,
            ]);
            throw $e; // Allow retry
        }
    }

    public function failed(mixed $event, \Throwable $exception): void
    {
        Log::error("CreditReferralOnFirstTransaction permanently failed", [
            'error' => $exception->getMessage(),
        ]);
    }
}