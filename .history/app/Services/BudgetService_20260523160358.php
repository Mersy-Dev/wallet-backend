<?php

namespace App\Services;

use App\Models\User;
use App\Models\Budget;
use App\Models\AuditLog;
use Illuminate\Support\Collection;
use Exception;

class BudgetService
{
    public function __construct(
        private NotificationService $notificationService,
    ) {
    }

    // -----------------------------------------------
    // CREATE BUDGET
    // -----------------------------------------------

    public function create(User $user, array $data): Budget
    {
        // Check for overlapping active budget of same category
        $exists = Budget::where('user_id', $user->id)
            ->where('category', $data['category'] ?? null)
            ->where('period', $data['period'])
            ->current()
            ->exists();

        if ($exists) {
            throw new Exception(
                'You already have an active ' . $data['period'] .
                ' budget for this category.'
            );
        }

        [$startDate, $endDate] = $this->calculatePeriodDates($data['period']);

        $budget = Budget::create([
            'user_id' => $user->id,
            'title' => $data['title'],
            'category' => $data['category'] ?? null,
            'amount_limit' => $data['amount_limit'],
            'spent_amount' => 0.00,
            'period' => $data['period'],
            'start_date' => $data['start_date'] ?? $startDate,
            'end_date' => $data['end_date'] ?? $endDate,
            'alert_threshold' => $data['alert_threshold'] ?? 80,
            'is_active' => true,
        ]);

        AuditLog::record(
            'budget.created',
            $user->id,
            "Budget created: {$budget->title} — ₦" . number_format($budget->amount_limit, 2)
        );

        return $budget;
    }

    // -----------------------------------------------
    // UPDATE BUDGET
    // -----------------------------------------------

    public function update(User $user, int $budgetId, array $data): Budget
    {
        $budget = Budget::where('user_id', $user->id)
            ->findOrFail($budgetId);

        $budget->update([
            'title' => $data['title'] ?? $budget->title,
            'amount_limit' => $data['amount_limit'] ?? $budget->amount_limit,
            'alert_threshold' => $data['alert_threshold'] ?? $budget->alert_threshold,
            'is_active' => $data['is_active'] ?? $budget->is_active,
        ]);

        return $budget->fresh();
    }

    // -----------------------------------------------
    // DELETE BUDGET
    // -----------------------------------------------

    public function delete(User $user, int $budgetId): void
    {
        $budget = Budget::where('user_id', $user->id)->findOrFail($budgetId);
        $budget->delete();

        AuditLog::record('budget.deleted', $user->id, "Budget deleted: {$budget->title}");
    }

    // -----------------------------------------------
    // GET USER BUDGETS
    // -----------------------------------------------

    public function getUserBudgets(User $user): Collection
    {
        return Budget::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(function (Budget $budget) {
                return array_merge($budget->toArray(), [
                    'spent_percentage' => $budget->getSpentPercentage(),
                    'remaining_amount' => $budget->getRemainingAmount(),
                    'is_exceeded' => $budget->isExceeded(),
                    'is_near_limit' => $budget->isNearLimit(),
                    'is_expired' => $budget->isExpired(),
                ]);
            });
    }

    // -----------------------------------------------
    // TRACK SPENDING AGAINST ACTIVE BUDGETS
    // Called after every debit transaction
    // -----------------------------------------------

    public function trackSpending(User $user, float $amount, string $category = 'other'): void
    {
        // Get all active budgets that match this category or are general
        $budgets = Budget::where('user_id', $user->id)
            ->current()
            ->where(function ($q) use ($category) {
                $q->whereNull('category')
                    ->orWhere('category', $category);
            })
            ->get();

        foreach ($budgets as $budget) {
            $previousSpent = $budget->spent_amount;
            $budget->increment('spent_amount', $amount);
            $budget->refresh();

            $percentage = $budget->getSpentPercentage();

            // Fire 80% alert (only once)
            if (
                $percentage >= $budget->alert_threshold &&
                !$budget->alert_sent_80 &&
                $previousSpent < ($budget->amount_limit * $budget->alert_threshold / 100)
            ) {
                $budget->update(['alert_sent_80' => true]);

                // Fire event — listener handles notification + broadcast
                event(new \App\Events\BudgetLimitApproaching(
                    user: $user,
                    budget: $budget,
                    spentPercentage: round($percentage, 1),
                    isExceeded: false,
                ));
            }

            // Fire 100% alert
            if ($budget->isExceeded() && !$budget->alert_sent_100) {
                $budget->update(['alert_sent_100' => true]);

                event(new \App\Events\BudgetLimitApproaching(
                    user: $user,
                    budget: $budget,
                    spentPercentage: 100,
                    isExceeded: true,
                ));
            }
        }
    }

    // -----------------------------------------------
    // RESET BUDGETS
    // Called by scheduler at start of new period
    // -----------------------------------------------

    public function resetExpiredBudgets(): int
    {
        $expired = Budget::where('is_active', true)
            ->where('end_date', '<', today())
            ->get();

        $count = 0;

        foreach ($expired as $budget) {
            [$startDate, $endDate] = $this->calculatePeriodDates($budget->period);

            $budget->update([
                'spent_amount' => 0.00,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'alert_sent_80' => false,
                'alert_sent_100' => false,
            ]);

            $count++;
        }

        return $count;
    }

    // -----------------------------------------------
    // CALCULATE PERIOD DATES
    // -----------------------------------------------

    private function calculatePeriodDates(string $period): array
    {
        return match ($period) {
            'weekly' => [
                now()->startOfWeek()->toDateString(),
                now()->endOfWeek()->toDateString(),
            ],
            'monthly' => [
                now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString(),
            ],
            default => throw new Exception("Invalid budget period: {$period}"),
        };
    }

    // -----------------------------------------------
    // GET BUDGET SUMMARY
    // -----------------------------------------------

    public function getSummary(User $user): array
    {
        $activeBudgets = Budget::where('user_id', $user->id)->current()->get();

        $totalLimit = $activeBudgets->sum('amount_limit');
        $totalSpent = $activeBudgets->sum('spent_amount');
        $totalRemaining = max(0, $totalLimit - $totalSpent);

        return [
            'total_budgets' => $activeBudgets->count(),
            'total_limit' => $totalLimit,
            'total_spent' => $totalSpent,
            'total_remaining' => $totalRemaining,
            'overall_percentage' => $totalLimit > 0
                ? round(($totalSpent / $totalLimit) * 100, 2)
                : 0,
            'budgets_exceeded' => $activeBudgets->filter(fn($b) => $b->isExceeded())->count(),
        ];
    }
}