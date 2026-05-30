<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Wallet extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'balance',
        'ledger_balance',
        'currency',
        'daily_limit',
        'single_transfer_limit',
        'is_frozen',
        'freeze_reason',
    ];

    protected $casts = [
        'balance'               => 'decimal:2',
        'ledger_balance'        => 'decimal:2',
        'daily_limit'           => 'decimal:2',
        'single_transfer_limit' => 'decimal:2',
        'is_frozen'             => 'boolean',
    ];

    // -----------------------------------------------
    // RELATIONSHIPS
    // -----------------------------------------------

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    // -----------------------------------------------
    // SCOPES
    // -----------------------------------------------

    public function scopeActive($query)
    {
        return $query->where('is_frozen', false);
    }

    // -----------------------------------------------
    // HELPERS
    // -----------------------------------------------

    public function isFrozen(): bool
    {
        return $this->is_frozen;
    }

    public function hasSufficientBalance(float $amount): bool
    {
        return $this->balance >= $amount;
    }

    public function isWithinDailyLimit(float $amount): bool
    {
        $todayTotal = $this->transactions()
            ->whereIn('type', ['transfer', 'withdrawal', 'bill_payment'])
            ->where('status', 'success')
            ->whereDate('created_at', today())
            ->sum('amount');

        return ($todayTotal + $amount) <= $this->daily_limit;
    }

    public function isWithinSingleLimit(float $amount): bool
    {
        return $amount <= $this->single_transfer_limit;
    }

    public function getFormattedBalanceAttribute(): string
    {
        return '₦' . number_format($this->balance, 2);
    }
}