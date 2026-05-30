<?php

namespace App\Services;

use App\Models\User;
use App\Models\Wallet;
use App\Models\Transaction;
use App\Models\AuditLog;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class TransactionService
{
    // -----------------------------------------------
    // CREATE TRANSACTION RECORD
    // Single source of truth for recording any transaction
    // -----------------------------------------------

    public function createRecord(
        Wallet $wallet,
        array $data
    ): Transaction {
        return Transaction::create([
            'wallet_id'         => $wallet->id,
            'sender_id'         => $data['sender_id'] ?? null,
            'receiver_id'       => $data['receiver_id'] ?? null,
            'type'              => $data['type'],
            'amount'            => $data['amount'],
            'fee'               => $data['fee'] ?? 0.00,
            'balance_before'    => $data['balance_before'],
            'balance_after'     => $data['balance_after'],
            'status'            => $data['status'] ?? 'success',
            'gateway'           => $data['gateway'] ?? 'internal',
            'gateway_reference' => $data['gateway_reference'] ?? null,
            'idempotency_key'   => $data['idempotency_key'] ?? null,
            'description'       => $data['description'] ?? null,
            'metadata'          => $data['metadata'] ?? null,
        ]);
    }

    // -----------------------------------------------
    // CHECK IDEMPOTENCY
    // Prevent duplicate transactions on retry
    // -----------------------------------------------

    public function isDuplicate(string $idempotencyKey): bool
    {
        return Transaction::where('idempotency_key', $idempotencyKey)->exists();
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?Transaction
    {
        return Transaction::where('idempotency_key', $idempotencyKey)->first();
    }

    // -----------------------------------------------
    // GET USER TRANSACTIONS (paginated)
    // -----------------------------------------------

    public function getUserTransactions(
        User $user,
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        $query = Transaction::forUser($user->id)
            ->with(['sender:id,name,email', 'receiver:id,name,email'])
            ->latest();

        // Filter by type
        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        // Filter by status
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // Filter by date range
        if (!empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }

        if (!empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        // Search by reference or description
        if (!empty($filters['search'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('reference', 'like', "%{$filters['search']}%")
                  ->orWhere('description', 'like', "%{$filters['search']}%");
            });
        }

        return $query->paginate($perPage);
    }

    // -----------------------------------------------
    // GET SINGLE TRANSACTION
    // -----------------------------------------------

    public function getTransaction(User $user, int $transactionId): ?Transaction
    {
        return Transaction::forUser($user->id)
            ->with(['sender:id,name,email', 'receiver:id,name,email'])
            ->findOrFail($transactionId);
    }

    // -----------------------------------------------
    // GET MONTHLY SPENDING SUMMARY
    // -----------------------------------------------

    public function getMonthlySummary(User $user): array
    {
        $thisMonth = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'withdrawal', 'bill_payment'])
            ->thisMonth()
            ->sum('amount');

        $lastMonth = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'withdrawal', 'bill_payment'])
            ->lastMonth()
            ->sum('amount');

        $percentChange = 0;
        if ($lastMonth > 0) {
            $percentChange = round((($thisMonth - $lastMonth) / $lastMonth) * 100, 2);
        }

        return [
            'this_month'     => $thisMonth,
            'last_month'     => $lastMonth,
            'percent_change' => $percentChange,
            'trend'          => $thisMonth > $lastMonth ? 'up' : 'down',
        ];
    }

    // -----------------------------------------------
    // GET SPENDING BY CATEGORY
    // Derived from transaction descriptions/metadata
    // -----------------------------------------------

    public function getSpendingByCategory(User $user, string $period = null): array
    {
        $period = $period ?? now()->format('Y-m');
        [$year, $month] = explode('-', $period);

        $transactions = Transaction::where('sender_id', $user->id)
            ->successful()
            ->whereIn('type', ['transfer', 'bill_payment'])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->get(['amount', 'type', 'description', 'metadata']);

        $categories = [
            'airtime'     => 0,
            'data'        => 0,
            'electricity' => 0,
            'transfer'    => 0,
            'other'       => 0,
        ];

        foreach ($transactions as $tx) {
            $meta = $tx->metadata ?? [];
            $cat  = $meta['category'] ?? $this->detectCategory($tx->description ?? '');
            if (array_key_exists($cat, $categories)) {
                $categories[$cat] += $tx->amount;
            } else {
                $categories['other'] += $tx->amount;
            }
        }

        $total = array_sum($categories);

        return array_map(function ($amount) use ($total) {
            return [
                'amount'     => $amount,
                'percentage' => $total > 0 ? round(($amount / $total) * 100, 2) : 0,
            ];
        }, $categories);
    }

    // -----------------------------------------------
    // DETECT CATEGORY FROM DESCRIPTION
    // Simple keyword matching for categorization
    // -----------------------------------------------

    private function detectCategory(string $description): string
    {
        $description = strtolower($description);

        if (str_contains($description, 'airtime')) return 'airtime';
        if (str_contains($description, 'data')) return 'data';
        if (str_contains($description, 'electricity') || str_contains($description, 'nepa') || str_contains($description, 'phcn')) return 'electricity';
        if (str_contains($description, 'transfer')) return 'transfer';

        return 'other';
    }

    // -----------------------------------------------
    // UPDATE TRANSACTION STATUS
    // -----------------------------------------------

    public function updateStatus(
        Transaction $transaction,
        string $status,
        array $metadata = []
    ): Transaction {
        $update = ['status' => $status];

        if (!empty($metadata)) {
            $existing = $transaction->metadata ?? [];
            $update['metadata'] = array_merge($existing, $metadata);
        }

        $transaction->update($update);

        AuditLog::record(
            "transaction.{$status}",
            $transaction->sender_id ?? $transaction->receiver_id,
            "Transaction {$transaction->reference} marked as {$status}",
            ['transaction_id' => $transaction->id]
        );

        return $transaction;
    }
}