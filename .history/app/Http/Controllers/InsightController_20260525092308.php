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

    // GET /api/v1/insights
    public function index(Request $request): JsonResponse
    {
        $insights = $this->insightService->getInsights($request->user());

        return response()->json([
            'success' => true,
            'data'    => $insights,
        ]);
    }

    // GET /api/v1/insights/monthly-summary
    public function monthlySummary(Request $request): JsonResponse
    {
        $data = $this->insightService->getMonthlyChartData($request->user());

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    // POST /api/v1/insights/generate
    // Manually trigger insight generation
    public function generate(Request $request): JsonResponse
    {
        $this->insightService->generateForUser($request->user());

        return response()->json([
            'success' => true,
            'message' => 'Insights refreshed.',
        ]);
    }
}