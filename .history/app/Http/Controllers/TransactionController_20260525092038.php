<?php

namespace App\Http\Controllers;

use App\Services\TransactionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class TransactionController extends Controller
{
    public function __construct(
        private TransactionService $transactionService,
    ) {}

    // -----------------------------------------------
    // GET ALL TRANSACTIONS (paginated + filtered)
    // GET /api/v1/transactions
    // -----------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type'   => ['nullable', 'string', 'in:deposit,withdrawal,transfer,bill_payment,reversal,savings_debit,savings_credit,referral_reward'],
            'status' => ['nullable', 'string', 'in:pending,processing,success,failed,reversed'],
            'from'   => ['nullable', 'date'],
            'to'     => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $perPage      = min($request->get('per_page', 15), 50);
        $transactions = $this->transactionService->getUserTransactions(
            $request->user(),
            $filters,
            $perPage
        );

        return response()->json([
            'success' => true,
            'data'    => [
                'transactions' => $transactions->items(),
                'pagination'   => [
                    'total'        => $transactions->total(),
                    'per_page'     => $transactions->perPage(),
                    'current_page' => $transactions->currentPage(),
                    'last_page'    => $transactions->lastPage(),
                    'has_more'     => $transactions->hasMorePages(),
                ],
            ],
        ]);
    }

    // -----------------------------------------------
    // GET SINGLE TRANSACTION
    // GET /api/v1/transactions/{id}
    // -----------------------------------------------

    public function show(Request $request, int $id): JsonResponse
    {
        $transaction = $this->transactionService->getTransaction($request->user(), $id);

        return response()->json([
            'success' => true,
            'data'    => $transaction,
        ]);
    }

    // -----------------------------------------------
    // GET MONTHLY SUMMARY
    // GET /api/v1/transactions/summary
    // -----------------------------------------------

    public function summary(Request $request): JsonResponse
    {
        $summary = $this->transactionService->getMonthlySummary($request->user());

        return response()->json([
            'success' => true,
            'data'    => $summary,
        ]);
    }

    // -----------------------------------------------
    // GET SPENDING BY CATEGORY
    // GET /api/v1/transactions/categories
    // -----------------------------------------------

    public function categories(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        $categories = $this->transactionService->getSpendingByCategory(
            $request->user(),
            $data['period'] ?? null
        );

        return response()->json([
            'success' => true,
            'data'    => $categories,
        ]);
    }
}