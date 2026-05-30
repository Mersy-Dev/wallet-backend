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

    // -----------------------------------------------
    // GET ALL BUDGETS
    // GET /api/v1/budgets
    // -----------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $user    = $request->user();
        $budgets = $this->budgetService->getUserBudgets($user);
        $summary = $this->budgetService->getSummary($user);

        return response()->json([
            'success' => true,
            'data'    => [
                'budgets' => $budgets,
                'summary' => $summary,
            ],
        ]);
    }

    // -----------------------------------------------
    // CREATE BUDGET
    // POST /api/v1/budgets
    // -----------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'           => ['required', 'string', 'max:100'],
            'amount_limit'    => ['required', 'numeric', 'min:500'],
            'period'          => ['required', 'string', 'in:weekly,monthly'],
            'category'        => ['nullable', 'string', 'max:50'],
            'alert_threshold' => ['nullable', 'integer', 'min:10', 'max:100'],
            'start_date'      => ['nullable', 'date'],
            'end_date'        => ['nullable', 'date', 'after:start_date'],
        ]);

        $budget = $this->budgetService->create($request->user(), $data);

        return response()->json([
            'success' => true,
            'message' => "Budget \"{$budget->title}\" created successfully.",
            'data'    => ['budget' => $budget],
        ], 201);
    }

    // -----------------------------------------------
    // UPDATE BUDGET
    // PUT /api/v1/budgets/{id}
    // -----------------------------------------------

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'title'           => ['nullable', 'string', 'max:100'],
            'amount_limit'    => ['nullable', 'numeric', 'min:500'],
            'alert_threshold' => ['nullable', 'integer', 'min:10', 'max:100'],
            'is_active'       => ['nullable', 'boolean'],
        ]);

        $budget = $this->budgetService->update($request->user(), $id, $data);

        return response()->json([
            'success' => true,
            'message' => 'Budget updated successfully.',
            'data'    => ['budget' => $budget],
        ]);
    }

    // -----------------------------------------------
    // DELETE BUDGET
    // DELETE /api/v1/budgets/{id}
    // -----------------------------------------------

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->budgetService->delete($request->user(), $id);

        return response()->json([
            'success' => true,
            'message' => 'Budget deleted successfully.',
        ]);
    }
}