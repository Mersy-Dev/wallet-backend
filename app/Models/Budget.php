<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Budget extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'title',
        'category',
        'amount_limit',
        'spent_amount',
        'period',
        'start_date',
        'end_date',
        'alert_threshold',
        'alert_sent_80',
        'alert_sent_100',
        'is_active',
    ];

    protected $casts = [
        'amount_limit'   => 'decimal:2',
        'spent_amount'   => 'decimal:2',
        'start_date'     => 'date',
        'end_date'       => 'date',
        'alert_sent_80'  => 'boolean',
        'alert_sent_100' => 'boolean',
        'is_active'      => 'boolean',
    ];

    // -----------------------------------------------
    // RELATIONSHIPS
    // -----------------------------------------------

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // -----------------------------------------------
    // SCOPES
    // -----------------------------------------------

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeCurrent($query)
    {
        return $query->where('start_date', '<=', today())
                     ->where('end_date', '>=', today())
                     ->where('is_active', true);
    }

    // -----------------------------------------------
    // HELPERS
    // -----------------------------------------------

    public function getRemainingAmount(): float
    {
        return max(0, $this->amount_limit - $this->spent_amount);
    }

    public function getSpentPercentage(): float
    {
        if ($this->amount_limit <= 0) return 0;
        return round(($this->spent_amount / $this->amount_limit) * 100, 2);
    }

    public function isExceeded(): bool
    {
        return $this->spent_amount >= $this->amount_limit;
    }

    public function isNearLimit(): bool
    {
        return $this->getSpentPercentage() >= $this->alert_threshold;
    }

    public function isExpired(): bool
    {
        return $this->end_date->isPast();
    }

    public function getFormattedLimitAttribute(): string
    {
        return '₦' . number_format($this->amount_limit, 2);
    }

    public function getFormattedSpentAttribute(): string
    {
        return '₦' . number_format($this->spent_amount, 2);
    }
}