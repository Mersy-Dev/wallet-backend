<?php

namespace App\Http\Controllers;

use App\Services\InsightService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class InsightController extends Controller
{
    public function __construct(
        private InsightService $insightService,
    ) {}

    // -----------------------------------------------
    // GET ALL INSIGHTS
    // GET /api/v1/insights
    // -----------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $insights = $this->insightService->getInsights($request->user());

        return response()->json([
            'success' => true,
            'data'    => [
                'insights' => $insights,
                'count'    => $insights->count(),
                'period'   => now()->format('F Y'),
            ],
        ]);
    }

    // -----------------------------------------------
    // MONTHLY CHART DATA (last 6 months)
    // GET /api/v1/insights/monthly-summary
    // -----------------------------------------------

    public function monthlySummary(Request $request): JsonResponse
    {
        $chartData = $this->insightService->getMonthlyChartData($request->user());

        return response()->json([
            'success' => true,
            'data'    => [
                'chart'  => $chartData,
                'period' => 'Last 6 months',
            ],
        ]);
    }

    // -----------------------------------------------
    // SPENDING CATEGORIES THIS MONTH
    // GET /api/v1/insights/spending-categories
    // -----------------------------------------------

    public function spendingCategories(Request $request): JsonResponse
    {
        $user = $request->user();

        $categories = \App\Models\Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['bill_payment', 'transfer'])
            ->whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->get(['amount', 'type', 'metadata'])
            ->groupBy(fn($tx) => $tx->metadata['category'] ?? $tx->type)
            ->map(fn($group, $category) => [
                'category'   => $category,
                'total'      => $group->sum('amount'),
                'count'      => $group->count(),
                'formatted'  => '₦' . number_format($group->sum('amount'), 2),
            ])
            ->values()
            ->sortByDesc('total')
            ->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'categories' => $categories,
                'period'     => now()->format('F Y'),
            ],
        ]);
    }

    // -----------------------------------------------
    // MANUALLY REFRESH INSIGHTS
    // POST /api/v1/insights/refresh
    // -----------------------------------------------

    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();

        $this->insightService->generateForUser($user);

        return response()->json([
            'success' => true,
            'message' => 'Insights refreshed successfully.',
        ]);
    }
}