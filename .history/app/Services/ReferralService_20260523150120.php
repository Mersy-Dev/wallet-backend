<?php

namespace App\Services;

use App\Models\User;
use App\Models\Referral;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Exception;

class ReferralService
{
    public function __construct(
        private WalletService $walletService,
        private TransactionService $transactionService,
        private NotificationService $notificationService,
    ) {}

    // -----------------------------------------------
    // APPLY REFERRAL CODE
    // Called when a new user registers with a code
    // -----------------------------------------------

    public function applyReferralCode(User $newUser, string $referralCode): ?Referral
    {
        // Validate code
        $referrer = User::where('referral_code', $referralCode)
            ->where('is_active', true)
            ->first();

        if (!$referrer) {
            throw new Exception('Invalid referral code.');
        }

        if ($referrer->id === $newUser->id) {
            throw new Exception('You cannot refer yourself.');
        }

        // Check if already referred
        if (Referral::where('referred_id', $newUser->id)->exists()) {
            throw new Exception('You have already used a referral code.');
        }

        // Create referral record (pending — reward credited after first transaction)
        $referral = Referral::create([
            'referrer_id'   => $referrer->id,
            'referred_id'   => $newUser->id,
            'reward_amount' => config('wallet.referral_reward_amount', 500),
            'reward_status' => 'pending',
        ]);

        // Update new user's referred_by field
        $newUser->update(['referred_by' => $referrer->id]);

        AuditLog::record(
            'referral.applied',
            $newUser->id,
            "Referral code applied: {$referralCode} — referred by {$referrer->name}"
        );

        return $referral;
    }

    // -----------------------------------------------
    // CREDIT REFERRAL REWARD
    // Called after referred user completes first transaction
    // -----------------------------------------------

    public function creditReferralReward(User $referredUser): void
    {
        $referral = Referral::where('referred_id', $referredUser->id)
            ->where('reward_status', 'pending')
            ->with('referrer.wallet')
            ->first();

        if (!$referral) return; // No pending referral

        $referrer       = $referral->referrer;
        $rewardAmount   = $referral->reward_amount;

        DB::transaction(function () use ($referral, $referrer, $referredUser, $rewardAmount) {
            $wallet        = $referrer->wallet;
            $balanceBefore = $wallet->balance;

            // Credit referrer's wallet
            $this->walletService->creditWallet(
                $wallet,
                $rewardAmount,
                "Referral reward for inviting {$referredUser->name}"
            );

            $wallet->refresh();

            // Record transaction
            $this->transactionService->createRecord($wallet, [
                'receiver_id'    => $referrer->id,
                'type'           => 'referral_reward',
                'amount'         => $rewardAmount,
                'fee'            => 0,
                'balance_before' => $balanceBefore,
                'balance_after'  => $wallet->balance,
                'status'         => 'success',
                'gateway'        => 'internal',
                'description'    => "Referral reward — {$referredUser->name} joined",
                'metadata'       => [
                    'referred_user_id'   => $referredUser->id,
                    'referred_user_name' => $referredUser->name,
                    'category'           => 'referral',
                ],
            ]);

            // Mark referral as credited
            $referral->markAsCredited();
        });

        // Notify referrer
        $this->notificationService->sendReferralNotification(
            $referrer,
            $referredUser,
            $rewardAmount
        );

        AuditLog::record(
            'referral.credited',
            $referrer->id,
            "Referral reward of ₦{$rewardAmount} credited for referring {$referredUser->name}"
        );
    }

    // -----------------------------------------------
    // GET REFERRAL STATS
    // -----------------------------------------------

    public function getStats(User $user): array
    {
        $referrals = Referral::where('referrer_id', $user->id)
            ->with('referred:id,name,email,created_at')
            ->orderByDesc('created_at')
            ->get();

        $totalEarned = $referrals->where('reward_status', 'credited')->sum('reward_amount');
        $pending     = $referrals->where('reward_status', 'pending')->count();

        return [
            'referral_code'    => $user->referral_code,
            'referral_link'    => config('app.url') . '/register?ref=' . $user->referral_code,
            'total_referrals'  => $referrals->count(),
            'credited'         => $referrals->where('reward_status', 'credited')->count(),
            'pending'          => $pending,
            'total_earned'     => $totalEarned,
            'reward_per_referral' => config('wallet.referral_reward_amount', 500),
            'referrals'        => $referrals->map(fn($r) => [
                'name'         => $r->referred->name,
                'email'        => $r->referred->email,
                'joined'       => $r->referred->created_at->format('d M Y'),
                'status'       => $r->reward_status,
                'reward'       => $r->reward_amount,
                'credited_at'  => $r->credited_at?->format('d M Y'),
            ]),
        ];
    }

    // -----------------------------------------------
    // GENERATE NEW REFERRAL CODE
    // If user wants to regenerate
    // -----------------------------------------------

    public function regenerateCode(User $user): string
    {
        $newCode = strtoupper(\Illuminate\Support\Str::random(8));

        $user->update(['referral_code' => $newCode]);

        AuditLog::record(
            'referral.code_regenerated',
            $user->id,
            "Referral code regenerated: {$newCode}"
        );

        return $newCode;
    }
}