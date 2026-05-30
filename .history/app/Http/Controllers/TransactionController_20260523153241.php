<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class TransactionController extends Controller
{
    // -----------------------------------------------
    // TRANSACTION HISTORY
    // GET /api/v1/transactions
    // -----------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'type'       => ['nullable', 'string', 'in:deposit,withdrawal,transfer,bill_payment,reversal,savings_debit,savings_credit,referral_reward'],
            'status'     => ['nullable', 'string', 'in:pending,processing,success,failed,reversed'],
            'from_date'  => ['nullable', 'date'],
            'to_date'    => ['nullable', 'date', 'after_or_equal:from_date'],
            'per_page'   => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $user      = $request->user();
        $perPage   = $request->input('per_page', 15);

        $query = Transaction::where(function ($q) use ($user) {
                $q->where('sender_id', $user->id)
                  ->orWhere('receiver_id', $user->id);
            })
            ->when($request->type,      fn($q, $v) => $q->where('type', $v))
            ->when($request->status,    fn($q, $v) => $q->where('status', $v))
            ->when($request->from_date, fn($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($request->to_date,   fn($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->orderByDesc('created_at');

        $transactions = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => [
                'transactions' => $transactions->map(fn($tx) => $this->formatTransaction($tx, $user->id)),
                'pagination'   => [
                    'current_page' => $transactions->currentPage(),
                    'last_page'    => $transactions->lastPage(),
                    'per_page'     => $transactions->perPage(),
                    'total'        => $transactions->total(),
                ],
            ],
        ]);
    }

    // -----------------------------------------------
    // TRANSACTION DETAIL
    // GET /api/v1/transactions/{id}
    // -----------------------------------------------

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $transaction = Transaction::where(function ($q) use ($user) {
                $q->where('sender_id', $user->id)
                  ->orWhere('receiver_id', $user->id);
            })
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => [
                'transaction' => $this->formatTransaction($transaction, $user->id, detailed: true),
            ],
        ]);
    }

    // -----------------------------------------------
    // FORMAT TRANSACTION HELPER
    // -----------------------------------------------

    private function formatTransaction(Transaction $tx, int $userId, bool $detailed = false): array
    {
        $direction = $tx->receiver_id === $userId ? 'credit' : 'debit';

        $base = [
            'id'          => $tx->id,
            'reference'   => $tx->reference,
            'type'        => $tx->type,
            'direction'   => $direction,
            'amount'      => $tx->amount,
            'fee'         => $tx->fee,
            'net_amount'  => $direction === 'debit'
                ? -($tx->amount + $tx->fee)
                : $tx->amount,
            'status'      => $tx->status,
            'description' => $tx->description,
            'created_at'  => $tx->created_at->toIso8601String(),
            'formatted_amount' => ($direction === 'debit' ? '-' : '+') .
                                  '₦' . number_format($tx->amount, 2),
        ];

        if ($detailed) {
            $base = array_merge($base, [
                'gateway'           => $tx->gateway,
                'gateway_reference' => $tx->gateway_reference,
                'balance_before'    => $tx->balance_before,
                'balance_after'     => $tx->balance_after,
                'metadata'          => $tx->metadata,
                'updated_at'        => $tx->updated_at->toIso8601String(),
            ]);
        }

        return $base;
    }
}