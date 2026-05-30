<?php

namespace App\Services;

use App\Models\User;
use App\Models\SavingsGoal;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Exception;

class SavingsService
{
    public function __construct(
        private WalletService $walletService,
        private TransactionService $transactionService,
        private NotificationService $notificationService,
    ) {}

    // -----------------------------------------------
    // CREATE SAVINGS GOAL
    // -----------------------------------------------

    public function create(User $user, array $data): SavingsGoal
    {
        if ($data['target_amount'] < 100) {
            throw new Exception('Minimum savings goal is ₦100.');
        }

        $goal = SavingsGoal::create([
            'user_id'            => $user->id,
            'title'              => $data['title'],
            'description'        => $data['description'] ?? null,
            'target_amount'      => $data['target_amount'],
            'current_amount'     => 0.00,
            'lock_status'        => $data['lock_status'] ?? 'unlocked',
            'auto_save'          => $data['auto_save'] ?? false,
            'auto_save_amount'   => $data['auto_save_amount'] ?? null,
            'auto_save_frequency' => $data['auto_save_frequency'] ?? null,
            'deadline'           => $data['deadline'] ?? null,
            'is_completed'       => false,
        ]);

        AuditLog::record(
            'savings.created',
            $user->id,
            "Savings goal created: {$goal->title} — target ₦" . number_format($goal->target_amount, 2)
        );

        return $goal;
    }

    // -----------------------------------------------
    // FUND SAVINGS GOAL
    // Debit wallet → credit savings goal
    // -----------------------------------------------

    public function fund(User $user, int $goalId, float $amount): array
    {
        $goal   = SavingsGoal::where('user_id', $user->id)->findOrFail($goalId);
        $wallet = $user->wallet;

        if ($goal->is_completed) {
            throw new Exception('This savings goal is already completed.');
        }

        if ($amount <= 0) {
            throw new Exception('Amount must be greater than zero.');
        }

        $this->walletService->validateTransaction($wallet, $amount, 'transfer');

        $result = DB::transaction(function () use ($user, $goal, $wallet, $amount) {
            $balanceBefore = $wallet->balance;

            // Debit wallet
            $this->walletService->debitWallet($wallet, $amount, "Savings: {$goal->title}");
            $wallet->refresh();

            // Credit savings goal
            $goal->increment('current_amount', $amount);
            $goal->refresh();

            // Record transaction
            $transaction = $this->transactionService->createRecord($wallet, [
                'sender_id'      => $user->id,
                'type'           => 'savings_debit',
                'amount'         => $amount,
                'fee'            => 0,
                'balance_before' => $balanceBefore,
                'balance_after'  => $wallet->balance,
                'status'         => 'success',
                'gateway'        => 'internal',
                'description'    => "Saved to: {$goal->title}",
                'metadata'       => [
                    'goal_id'    => $goal->id,
                    'goal_title' => $goal->title,
                    'category'   => 'savings',
                ],
            ]);

            // Check if goal is now complete
            if ($goal->isComplete() && !$goal->is_completed) {
                $goal->update([
                    'is_completed' => true,
                    'completed_at' => now(),
                ]);
            }

            return [
                'goal'        => $goal,
                'transaction' => $transaction,
                'completed'   => $goal->is_completed,
            ];
        });

        // Notifications outside DB transaction
        $event = $result['completed'] ? 'completed' : 'funded';
        $this->notificationService->sendSavingsNotification($user, $goal->title, $event);

        AuditLog::record(
            'savings.funded',
            $user->id,
            "Saved ₦{$amount} to goal: {$goal->title}"
        );

        return [
            'message'    => $result['completed']
                ? "Goal completed! 🎉 You saved ₦" . number_format($goal->target_amount, 2) . " for \"{$goal->title}\"."
                : "₦" . number_format($amount, 2) . " saved to \"{$goal->title}\".",
            'goal'        => $result['goal']->fresh(),
            'transaction' => $result['transaction'],
            'progress'    => $result['goal']->getProgressPercentage(),
        ];
    }

    // -----------------------------------------------
    // WITHDRAW FROM SAVINGS GOAL
    // -----------------------------------------------

    public function withdraw(User $user, int $goalId, float $amount = null): array
    {
        $goal   = SavingsGoal::where('user_id', $user->id)->findOrFail($goalId);
        $wallet = $user->wallet;

        if (!$goal->canWithdraw()) {
            throw new Exception(
                'This savings goal is locked until ' .
                $goal->deadline?->format('d M Y') .
                '. You cannot withdraw before the deadline.'
            );
        }

        if ($goal->current_amount <= 0) {
            throw new Exception('No funds available in this savings goal.');
        }

        // Default to full withdrawal
        $withdrawAmount = $amount ?? $goal->current_amount;

        if ($withdrawAmount > $goal->current_amount) {
            throw new Exception(
                'Withdrawal amount exceeds savings balance of ₦' .
                number_format($goal->current_amount, 2)
            );
        }

        $result = DB::transaction(function () use ($user, $goal, $wallet, $withdrawAmount) {
            $balanceBefore = $wallet->balance;

            // Debit savings goal
            $goal->decrement('current_amount', $withdrawAmount);
            $goal->refresh();

            // Credit wallet
            $this->walletService->creditWallet($wallet, $withdrawAmount, "Withdrawal from: {$goal->title}");
            $wallet->refresh();

            // Record transaction
            $transaction = $this->transactionService->createRecord($wallet, [
                'receiver_id'    => $user->id,
                'type'           => 'savings_credit',
                'amount'         => $withdrawAmount,
                'fee'            => 0,
                'balance_before' => $balanceBefore,
                'balance_after'  => $wallet->balance,
                'status'         => 'success',
                'gateway'        => 'internal',
                'description'    => "Withdrawn from: {$goal->title}",
                'metadata'       => [
                    'goal_id'    => $goal->id,
                    'goal_title' => $goal->title,
                    'category'   => 'savings',
                ],
            ]);

            return ['goal' => $goal, 'transaction' => $transaction];
        });

        $this->notificationService->sendSavingsNotification($user, $goal->title, 'withdrawn');

        AuditLog::record(
            'savings.withdrawn',
            $user->id,
            "Withdrew ₦{$withdrawAmount} from goal: {$goal->title}"
        );

        return [
            'message'     => "₦" . number_format($withdrawAmount, 2) . " withdrawn from \"{$goal->title}\".",
            'goal'        => $result['goal']->fresh(),
            'transaction' => $result['transaction'],
        ];
    }

    // -----------------------------------------------
    // DELETE SAVINGS GOAL
    // Auto-withdraws remaining balance first
    // -----------------------------------------------

    public function delete(User $user, int $goalId): void
    {
        $goal = SavingsGoal::where('user_id', $user->id)->findOrFail($goalId);

        if ($goal->current_amount > 0) {
            if (!$goal->canWithdraw()) {
                throw new Exception('Cannot delete a locked savings goal with balance. Wait until ' . $goal->deadline?->format('d M Y'));
            }
            // Auto-withdraw balance back to wallet
            $this->withdraw($user, $goalId, $goal->current_amount);
        }

        $goal->delete();

        AuditLog::record('savings.deleted', $user->id, "Deleted savings goal: {$goal->title}");
    }

    // -----------------------------------------------
    // GET USER SAVINGS GOALS
    // -----------------------------------------------

    public function getUserGoals(User $user): Collection
    {
        return SavingsGoal::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(function (SavingsGoal $goal) {
                return array_merge($goal->toArray(), [
                    'progress_percentage' => $goal->getProgressPercentage(),
                    'remaining_amount'    => $goal->getRemainingAmount(),
                    'can_withdraw'        => $goal->canWithdraw(),
                    'formatted_target'    => $goal->formatted_target,
                    'formatted_current'   => $goal->formatted_current,
                ]);
            });
    }

    // -----------------------------------------------
    // PROCESS AUTO SAVINGS
    // Called by scheduler daily/weekly/monthly
    // -----------------------------------------------

    public function processAutoSavings(string $frequency): array
    {
        $goals = SavingsGoal::with('user.wallet')
            ->where('auto_save', true)
            ->where('auto_save_frequency', $frequency)
            ->where('is_completed', false)
            ->get();

        $results = ['processed' => 0, 'failed' => 0, 'total_saved' => 0];

        foreach ($goals as $goal) {
            try {
                $this->fund($goal->user, $goal->id, $goal->auto_save_amount);
                $results['processed']++;
                $results['total_saved'] += $goal->auto_save_amount;
            } catch (Exception $e) {
                $results['failed']++;
                \Log::warning(
                    "Auto-save failed for goal {$goal->id}: " . $e->getMessage()
                );

                // Notify user of failed auto-save
                $this->notificationService->createInApp($goal->user, [
                    'title'   => 'Auto-Save Failed',
                    'message' => "Auto-save for \"{$goal->title}\" failed. Check your wallet balance.",
                    'type'    => 'savings',
                ]);
            }
        }

        return $results;
    }

    // -----------------------------------------------
    // GET SAVINGS SUMMARY
    // -----------------------------------------------

    public function getSummary(User $user): array
    {
        $goals = SavingsGoal::where('user_id', $user->id)->get();

        return [
            'total_goals'     => $goals->count(),
            'active_goals'    => $goals->where('is_completed', false)->count(),
            'completed_goals' => $goals->where('is_completed', true)->count(),
            'total_saved'     => $goals->sum('current_amount'),
            'total_target'    => $goals->sum('target_amount'),
            'overall_progress' => $goals->sum('target_amount') > 0
                ? round(($goals->sum('current_amount') / $goals->sum('target_amount')) * 100, 2)
                : 0,
        ];
    }
}