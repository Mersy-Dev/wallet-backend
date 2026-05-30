<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavingsGoal extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'title',
        'description',
        'target_amount',
        'current_amount',
        'lock_status',
        'auto_save',
        'auto_save_amount',
        'auto_save_frequency',
        'deadline',
        'is_completed',
        'completed_at',
    ];

    protected $casts = [
        'target_amount'    => 'decimal:2',
        'current_amount'   => 'decimal:2',
        'auto_save_amount' => 'decimal:2',
        'auto_save'        => 'boolean',
        'is_completed'     => 'boolean',
        'deadline'         => 'date',
        'completed_at'     => 'datetime',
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
        return $query->where('is_completed', false);
    }

    public function scopeAutoSave($query)
    {
        return $query->where('auto_save', true);
    }

    public function scopeLocked($query)
    {
        return $query->where('lock_status', 'locked');
    }

    // -----------------------------------------------
    // HELPERS
    // -----------------------------------------------

    public function getProgressPercentage(): float
    {
        if ($this->target_amount <= 0) return 0;
        return min(100, round(($this->current_amount / $this->target_amount) * 100, 2));
    }

    public function getRemainingAmount(): float
    {
        return max(0, $this->target_amount - $this->current_amount);
    }

    public function isLocked(): bool
    {
        return $this->lock_status === 'locked';
    }

    public function canWithdraw(): bool
    {
        if ($this->lock_status === 'unlocked') return true;
        if ($this->deadline && $this->deadline->isPast()) return true;
        return false;
    }

    public function isComplete(): bool
    {
        return $this->current_amount >= $this->target_amount;
    }

    public function getFormattedTargetAttribute(): string
    {
        return '₦' . number_format($this->target_amount, 2);
    }

    public function getFormattedCurrentAttribute(): string
    {
        return '₦' . number_format($this->current_amount, 2);
    }
}