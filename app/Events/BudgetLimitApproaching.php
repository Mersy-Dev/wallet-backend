<?php

namespace App\Events;

use App\Models\User;
use App\Models\Budget;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class BudgetLimitApproaching implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly User   $user,
        public readonly Budget $budget,
        public readonly float  $spentPercentage,
        public readonly bool   $isExceeded,
    ) {}

    // -----------------------------------------------
    // BROADCAST ON USER'S NOTIFICATION CHANNEL
    // Separate channel from wallet to keep concerns clean
    // -----------------------------------------------

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("notifications.{$this->user->id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'budget.alert';
    }

    public function broadcastWith(): array
    {
        return [
            'event'             => 'budget.alert',
            'budget_id'         => $this->budget->id,
            'budget_title'      => $this->budget->title,
            'spent_percentage'  => $this->spentPercentage,
            'spent_amount'      => $this->budget->spent_amount,
            'limit_amount'      => $this->budget->amount_limit,
            'remaining_amount'  => max(0, $this->budget->amount_limit - $this->budget->spent_amount),
            'is_exceeded'       => $this->isExceeded,
            'alert_message'     => $this->isExceeded
                ? "You have exceeded your \"{$this->budget->title}\" budget!"
                : "You've used {$this->spentPercentage}% of your \"{$this->budget->title}\" budget.",
            'timestamp'         => now()->toIso8601String(),
        ];
    }
}