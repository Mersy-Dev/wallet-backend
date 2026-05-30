<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'reference',
        'idempotency_key',
        'sender_id',
        'receiver_id',
        'wallet_id',
        'type',
        'amount',
        'fee',
        'balance_before',
        'balance_after',
        'status',
        'gateway',
        'gateway_reference',
        'description',
        'metadata',
    ];

    protected $casts = [
        'amount'         => 'decimal:2',
        'fee'            => 'decimal:2',
        'balance_before' => 'decimal:2',
        'balance_after'  => 'decimal:2',
        'metadata'       => 'array',
        'created_at'     => 'datetime',
    ];

    // -----------------------------------------------
    // BOOT — Auto-generate UUID reference
    // -----------------------------------------------
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Transaction $transaction) {
            if (empty($transaction->reference)) {
                $transaction->reference = (string) Str::uuid();
            }
        });
    }

    // -----------------------------------------------
    // RELATIONSHIPS
    // -----------------------------------------------

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_id');
    }

    // -----------------------------------------------
    // SCOPES
    // -----------------------------------------------

    public function scopeSuccessful($query)
    {
        return $query->where('status', 'success');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('sender_id', $userId)
              ->orWhere('receiver_id', $userId);
        });
    }

    public function scopeThisMonth($query)
    {
        return $query->whereMonth('created_at', now()->month)
                     ->whereYear('created_at', now()->year);
    }

    public function scopeLastMonth($query)
    {
        return $query->whereMonth('created_at', now()->subMonth()->month)
                     ->whereYear('created_at', now()->subMonth()->year);
    }

    // -----------------------------------------------
    // HELPERS
    // -----------------------------------------------

    public function isSuccessful(): bool
    {
        return $this->status === 'success';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isDebit(int $userId): bool
    {
        return $this->sender_id === $userId;
    }

    public function isCredit(int $userId): bool
    {
        return $this->receiver_id === $userId;
    }

    public function getFormattedAmountAttribute(): string
    {
        return '₦' . number_format($this->amount, 2);
    }

    public function getDirectionAttribute(): string
    {
        return match ($this->type) {
            'deposit', 'reversal', 'referral_reward' => 'credit',
            'withdrawal', 'bill_payment'              => 'debit',
            'transfer'                                => 'transfer',
            default                                   => 'unknown',
        };
    }
}