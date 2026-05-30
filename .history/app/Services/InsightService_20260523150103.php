<?php

namespace App\Services;

use App\Models\User;
use App\Models\Insight;
use App\Models\Transaction;
use Illuminate\Support\Collection;

class InsightService
{
    // -----------------------------------------------
    // GET ALL ACTIVE INSIGHTS FOR USER
    // -----------------------------------------------

    public function getInsights(User $user): Collection
    {
        // Delete expired first
        Insight::where('user_id', $user->id)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->delete();

        // Generate fresh insights if none exist for current month
        $period = now()->format('Y-m');
        $count  = Insight::where('user_id', $user->id)
            ->where('period', $period)
            ->count();

        if ($count === 0) {
            $this->generateForUser($user);
        }

        return Insight::where('user_id', $user->id)
            ->active()
            ->orderByDesc('created_at')
            ->get();
    }

    // -----------------------------------------------
    // GENERATE ALL INSIGHTS FOR A USER
    // Called by scheduler or on demand
    // -----------------------------------------------

    public function generateForUser(User $user): void
    {
        $period = now()->format('Y-m');

        // Delete old insights for this period to regenerate
        Insight::where('user_id', $user->id)
            ->where('period', $period)
            ->delete();

        $insights = [];

        $insights = array_merge($insights, $this->generateSpendingSummary($user, $period));
        $insights = array_merge($insights, $this->generateSpendingComparison($user, $period));
        $insights = array_merge($insights, $this->generateCategoryWarnings($user, $period));
        $insights = array_merge($insights, $this->generateSavingsInsights($user));
        $insights = array_merge($insights, $this->generateBehaviorInsights($user, $period));

        foreach ($insights as $insight) {
            Insight::create(array_merge($insight, [
                'user_id'    => $user->id,
                'period'     => $period,
                'expires_at' => now()->endOfMonth(),
            ]));
        }
    }

    // -----------------------------------------------
    // MONTHLY SPENDING SUMMARY
    // -----------------------------------------------

    private function generateSpendingSummary(User $user, string $period): array
    {
        [$year, $month] = explode('-', $period);

        $totalSpent = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'withdrawal', 'bill_payment', 'savings_debit'])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->sum('amount');

        $totalReceived = Transaction::where('receiver_id', $user->id)
            ->successful()
            ->whereIn('type', ['deposit', 'transfer'])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->sum('amount');

        $txCount = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->count();

        if ($totalSpent === 0 && $totalReceived === 0) return [];

        return [[
            'type'    => 'spending_summary',
            'title'   => 'Monthly Summary',
            'message' => "This month you spent ₦" . number_format($totalSpent, 2) .
                         " and received ₦" . number_format($totalReceived, 2) .
                         " across {$txCount} transactions.",
            'data'    => [
                'total_spent'    => $totalSpent,
                'total_received' => $totalReceived,
                'tx_count'       => $txCount,
            ],
        ]];
    }

    // -----------------------------------------------
    // COMPARE THIS MONTH VS LAST MONTH
    // -----------------------------------------------

    private function generateSpendingComparison(User $user, string $period): array
    {
        [$year, $month] = explode('-', $period);

        $thisMonth = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'bill_payment'])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->sum('amount');

        $lastMonthDate = now()->subMonth();
        $lastMonth = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'bill_payment'])
            ->whereYear('created_at', $lastMonthDate->year)
            ->whereMonth('created_at', $lastMonthDate->month)
            ->sum('amount');

        if ($lastMonth == 0) return [];

        $diff       = $thisMonth - $lastMonth;
        $percentage = round(abs($diff / $lastMonth) * 100, 1);
        $isHigher   = $diff > 0;

        if ($percentage < 5) return []; // Not significant enough

        $message = $isHigher
            ? "You've spent {$percentage}% more this month compared to last month. ₦" .
              number_format(abs($diff), 2) . " more than usual."
            : "Great job! You've spent {$percentage}% less this month compared to last month. " .
              "You saved ₦" . number_format(abs($diff), 2) . " more.";

        return [[
            'type'    => 'comparison',
            'title'   => $isHigher ? '📈 Spending Increased' : '📉 Spending Decreased',
            'message' => $message,
            'data'    => [
                'this_month'  => $thisMonth,
                'last_month'  => $lastMonth,
                'difference'  => $diff,
                'percentage'  => $percentage,
                'trend'       => $isHigher ? 'up' : 'down',
            ],
        ]];
    }

    // -----------------------------------------------
    // CATEGORY WARNINGS
    // Alert if user spends heavily in one category
    // -----------------------------------------------

    private function generateCategoryWarnings(User $user, string $period): array
    {
        [$year, $month] = explode('-', $period);

        $transactions = Transaction::where('sender_id', $user->id)
            ->successful()
            ->where('type', 'bill_payment')
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->get(['amount', 'metadata']);

        $categories = [];
        foreach ($transactions as $tx) {
            $cat = ($tx->metadata['category'] ?? 'other');
            $categories[$cat] = ($categories[$cat] ?? 0) + $tx->amount;
        }

        if (empty($categories)) return [];

        $totalBills = array_sum($categories);
        $insights   = [];

        foreach ($categories as $cat => $amount) {
            $pct = round(($amount / $totalBills) * 100, 1);
            if ($pct >= 50 && $amount >= 2000) {
                $insights[] = [
                    'type'    => 'warning',
                    'title'   => '⚠️ High ' . ucfirst($cat) . ' Spending',
                    'message' => ucfirst($cat) . " accounts for {$pct}% of your bill payments this month " .
                                 "(₦" . number_format($amount, 2) . "). Consider reviewing this.",
                    'data'    => [
                        'category'   => $cat,
                        'amount'     => $amount,
                        'percentage' => $pct,
                    ],
                ];
            }
        }

        return $insights;
    }

    // -----------------------------------------------
    // SAVINGS INSIGHTS
    // -----------------------------------------------

    private function generateSavingsInsights(User $user): array
    {
        $totalSaved  = $user->savingsGoals()->sum('current_amount');
        $activeGoals = $user->savingsGoals()->where('is_completed', false)->count();
        $insights    = [];

        if ($totalSaved >= 10000) {
            $insights[] = [
                'type'    => 'achievement',
                'title'   => '🏆 Savings Milestone',
                'message' => "You've saved a total of ₦" . number_format($totalSaved, 2) .
                             " across your savings goals. Keep it up!",
                'data'    => ['total_saved' => $totalSaved],
            ];
        }

        if ($activeGoals === 0 && $totalSaved < 5000) {
            $insights[] = [
                'type'    => 'suggestion',
                'title'   => '💡 Start Saving',
                'message' => "You don't have any active savings goals. " .
                             "Consider creating one for something you want to achieve.",
                'data'    => [],
            ];
        }

        // Check for goals near deadline
        $nearDeadline = $user->savingsGoals()
            ->where('is_completed', false)
            ->whereNotNull('deadline')
            ->where('deadline', '<=', now()->addDays(7))
            ->where('deadline', '>=', today())
            ->get();

        foreach ($nearDeadline as $goal) {
            $daysLeft  = today()->diffInDays($goal->deadline);
            $remaining = $goal->getRemainingAmount();

            $insights[] = [
                'type'    => 'warning',
                'title'   => '⏰ Goal Deadline Approaching',
                'message' => "Your savings goal \"{$goal->title}\" is due in {$daysLeft} day(s). " .
                             "You still need ₦" . number_format($remaining, 2) . " to reach your target.",
                'data'    => [
                    'goal_id'   => $goal->id,
                    'days_left' => $daysLeft,
                    'remaining' => $remaining,
                ],
            ];
        }

        return $insights;
    }

    // -----------------------------------------------
    // BEHAVIOR INSIGHTS
    // Detect spending patterns
    // -----------------------------------------------

    private function generateBehaviorInsights(User $user, string $period): array
    {
        [$year, $month] = explode('-', $period);
        $insights = [];

        // Check weekend vs weekday spending
        $weekendSpend = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'bill_payment'])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->get()
            ->filter(fn($tx) => $tx->created_at->isWeekend())
            ->sum('amount');

        $weekdaySpend = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'bill_payment'])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->get()
            ->filter(fn($tx) => !$tx->created_at->isWeekend())
            ->sum('amount');

        $totalSpend = $weekendSpend + $weekdaySpend;

        if ($totalSpend > 0 && $weekendSpend > 0) {
            $weekendPct = round(($weekendSpend / $totalSpend) * 100, 1);

            if ($weekendPct >= 40) {
                $insights[] = [
                    'type'    => 'suggestion',
                    'title'   => '📅 Weekend Spending Pattern',
                    'message' => "{$weekendPct}% of your spending happens on weekends " .
                                 "(₦" . number_format($weekendSpend, 2) . "). " .
                                 "Consider setting a weekend spending cap.",
                    'data'    => [
                        'weekend_spend'  => $weekendSpend,
                        'weekday_spend'  => $weekdaySpend,
                        'weekend_pct'    => $weekendPct,
                    ],
                ];
            }
        }

        // Large single transaction warning
        $largeTransactions = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->where('amount', '>=', 20000)
            ->count();

        if ($largeTransactions >= 3) {
            $insights[] = [
                'type'    => 'warning',
                'title'   => '💸 Multiple Large Transactions',
                'message' => "You made {$largeTransactions} transactions of ₦20,000 or more this month. " .
                             "Review these to ensure they are all intentional.",
                'data'    => ['count' => $largeTransactions],
            ];
        }

        return $insights;
    }

    // -----------------------------------------------
    // GET MONTHLY CHART DATA
    // Last 6 months spending trend
    // -----------------------------------------------

    public function getMonthlyChartData(User $user): array
    {
        $data = [];

        for ($i = 5; $i >= 0; $i--) {
            $date  = now()->subMonths($i);
            $label = $date->format('M Y');

            $spent = Transaction::where('sender_id', $user->id)
                ->successful()
                ->whereIn('type', ['transfer', 'withdrawal', 'bill_payment'])
                ->whereYear('created_at', $date->year)
                ->whereMonth('created_at', $date->month)
                ->sum('amount');

            $received = Transaction::where('receiver_id', $user->id)
                ->successful()
                ->whereIn('type', ['deposit', 'transfer'])
                ->whereYear('created_at', $date->year)
                ->whereMonth('created_at', $date->month)
                ->sum('amount');

            $data[] = [
                'month'    => $label,
                'spent'    => $spent,
                'received' => $received,
            ];
        }

        return $data;
    }
}