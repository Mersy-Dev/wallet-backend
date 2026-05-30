<?php

namespace App\Http\Controllers;

use App\Services\SavingsService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SavingsController extends Controller
{
    public function __construct(
        private SavingsService $savingsService,
    ) {}

    // -----------------------------------------------
    // GET ALL SAVINGS GOALS
    // GET /api/v1/savings
    // -----------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $user    = $request->user();
        $goals   = $this->savingsService->getUserGoals($user);
        $summary = $this->savingsService->getSummary($user);

        return response()->json([
            'success' => true,
            'data'    => [
                'goals'   => $goals,
                'summary' => $summary,
            ],
        ]);
    }

    // -----------------------------------------------
    // CREATE SAVINGS GOAL
    // POST /api/v1/savings
    // -----------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'               => ['required', 'string', 'max:100'],
            'description'         => ['nullable', 'string', 'max:255'],
            'target_amount'       => ['required', 'numeric', 'min:100'],
            'lock_status'         => ['nullable', 'string', 'in:locked,unlocked'],
            'deadline'            => ['nullable', 'date', 'after:today'],
            'auto_save'           => ['nullable', 'boolean'],
            'auto_save_amount'    => ['required_if:auto_save,true', 'nullable', 'numeric', 'min:50'],
            'auto_save_frequency' => ['required_if:auto_save,true', 'nullable', 'string', 'in:daily,weekly,monthly'],
        ]);

        $goal = $this->savingsService->create($request->user(), $data);

        return response()->json([
            'success' => true,
            'message' => "Savings goal \"{$goal->title}\" created successfully.",
            'data'    => ['goal' => $goal],
        ], 201);
    }

    // -----------------------------------------------
    // FUND A SAVINGS GOAL
    // POST /api/v1/savings/{id}/fund
    // -----------------------------------------------

    public function fund(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:50'],
        ]);

        $result = $this->savingsService->fund(
            user: $request->user(),
            goalId: $id,
            amount: $data['amount']
        );

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => [
                'goal'        => $result['goal'],
                'transaction' => $result['transaction'],
                'progress'    => $result['progress'],
            ],
        ]);
    }

    // -----------------------------------------------
    // WITHDRAW FROM SAVINGS GOAL
    // POST /api/v1/savings/{id}/withdraw
    // -----------------------------------------------

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:50'],
        ]);

        $result = $this->savingsService->withdraw(
            user: $request->user(),
            goalId: $id,
            amount: $data['amount'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => [
                'goal'        => $result['goal'],
                'transaction' => $result['transaction'],
            ],
        ]);
    }

    // -----------------------------------------------
    // DELETE SAVINGS GOAL
    // DELETE /api/v1/savings/{id}
    // -----------------------------------------------

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->savingsService->delete($request->user(), $id);

        return response()->json([
            'success' => true,
            'message' => 'Savings goal deleted. Any remaining balance has been returned to your wallet.',
        ]);
    }
}