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

    // GET /api/v1/savings
    public function index(Request $request): JsonResponse
    {
        $goals   = $this->savingsService->getUserGoals($request->user());
        $summary = $this->savingsService->getSummary($request->user());

        return response()->json([
            'success' => true,
            'data'    => [
                'summary' => $summary,
                'goals'   => $goals,
            ],
        ]);
    }

    // POST /api/v1/savings
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title'               => ['required', 'string', 'max:100'],
            'description'         => ['nullable', 'string', 'max:255'],
            'target_amount'       => ['required', 'numeric', 'min:100'],
            'lock_status'         => ['nullable', 'in:locked,unlocked'],
            'auto_save'           => ['nullable', 'boolean'],
            'auto_save_amount'    => ['nullable', 'numeric', 'min:50', 'required_if:auto_save,true'],
            'auto_save_frequency' => ['nullable', 'in:daily,weekly,monthly', 'required_if:auto_save,true'],
            'deadline'            => ['nullable', 'date', 'after:today'],
        ]);

        $goal = $this->savingsService->create($request->user(), $data);

        return response()->json([
            'success' => true,
            'message' => 'Savings goal created.',
            'data'    => $goal,
        ], 201);
    }

    // POST /api/v1/savings/{id}/fund
    public function fund(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:50'],
        ]);

        $result = $this->savingsService->fund($request->user(), $id, (float) $data['amount']);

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

    // POST /api/v1/savings/{id}/withdraw
    public function withdraw(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:50'],
        ]);

        $result = $this->savingsService->withdraw(
            $request->user(),
            $id,
            isset($data['amount']) ? (float) $data['amount'] : null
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

    // DELETE /api/v1/savings/{id}
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->savingsService->delete($request->user(), $id);

        return response()->json([
            'success' => true,
            'message' => 'Savings goal deleted and balance returned to wallet.',
        ]);
    }
}