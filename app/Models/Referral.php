<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Referral extends Model
{
    use HasFactory;

    protected $fillable = [
        'referrer_id',
        'referred_id',
        'reward_amount',
        'reward_status',
        'credited_at',
    ];

    protected $casts = [
        'reward_amount' => 'decimal:2',
        'credited_at'   => 'datetime',
    ];

    // -----------------------------------------------
    // RELATIONSHIPS
    // -----------------------------------------------

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referred(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_id');
    }

    // -----------------------------------------------
    // SCOPES
    // -----------------------------------------------

    public function scopePending($query)
    {
        return $query->where('reward_status', 'pending');
    }

    public function scopeCredited($query)
    {
        return $query->where('reward_status', 'credited');
    }

    // -----------------------------------------------
    // HELPERS
    // -----------------------------------------------

    public function isCredited(): bool
    {
        return $this->reward_status === 'credited';
    }

    public function markAsCredited(): void
    {
        $this->update([
            'reward_status' => 'credited',
            'credited_at'   => now(),
        ]);
    }
}