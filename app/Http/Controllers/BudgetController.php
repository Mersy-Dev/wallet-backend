<?php

namespace App\Http\Controllers;

use App\Services\BudgetService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class BudgetController extends Controller
{
    public function __construct(
        private BudgetService $budgetService,
    ) {}

    // GET /api/v1/budgets
    public function index(Request $request): JsonResponse
    {
        $budgets = $this->budgetService->getUserBudgets($request->user());
        $summary = $this->budgetService->getSummary($request->user());

        return response()->json([
            'success' => true,
            'data'    => [
                'summary' => $summary,
                'budgets' => $budgets,
            ],
        ]);
    }

    // POST /api/v1/budgets
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'           => ['required', 'string', 'max:100'],
            'category'        => ['nullable', 'string', 'in:airtime,data,electricity,transfer,food,transport,shopping,other'],
            'amount_limit'    => ['required', 'numeric', 'min:100'],
            'period'          => ['required', 'in:weekly,monthly'],
            'alert_threshold' => ['nullable', 'integer', 'min:10', 'max:100'],
            'start_date'      => ['nullable', 'date'],
            'end_date'        => ['nullable', 'date', 'after:start_date'],
        ]);

        $budget = $this->budgetService->create($request->user(), $data);

        return response()->json([
            'success' => true,
            'message' => 'Budget created successfully.',
            'data'    => $budget,
        ], 201);
    }

    // PUT /api/v1/budgets/{id}
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'title'           => ['nullable', 'string', 'max:100'],
            'amount_limit'    => ['nullable', 'numeric', 'min:100'],
            'alert_threshold' => ['nullable', 'integer', 'min:10', 'max:100'],
            'is_active'       => ['nullable', 'boolean'],
        ]);

        $budget = $this->budgetService->update($request->user(), $id, $data);

        return response()->json([
            'success' => true,
            'message' => 'Budget updated.',
            'data'    => $budget,
        ]);
    }

    // DELETE /api/v1/budgets/{id}
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->budgetService->delete($request->user(), $id);

        return response()->json([
            'success' => true,
            'message' => 'Budget deleted.',
        ]);
    }
}