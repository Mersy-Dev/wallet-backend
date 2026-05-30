<?php

namespace App\Events;

use App\Models\User;
use App\Models\Transaction;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WalletFunded implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly User        $user,
        public readonly Transaction $transaction,
        public readonly float       $newBalance,
        public readonly float       $amount,
    ) {}

    // -----------------------------------------------
    // BROADCAST ON PRIVATE USER CHANNEL
    // Frontend subscribes to: private-wallet.{userId}
    // -----------------------------------------------

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("wallet.{$this->user->id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'wallet.funded';
    }

    /**
     * Only the data the frontend needs to update the UI.
     * Never expose sensitive fields like balance_before.
     */
    public function broadcastWith(): array
    {
        return [
            'event'           => 'wallet.funded',
            'amount'          => $this->amount,
            'new_balance'     => $this->newBalance,
            'formatted_amount'  => '₦' . number_format($this->amount, 2),
            'formatted_balance' => '₦' . number_format($this->newBalance, 2),
            'reference'       => $this->transaction->reference,
            'timestamp'       => now()->toIso8601String(),
        ];
    }

    /**
     * Only broadcast if user is active.
     * Prevents broadcasting for suspended accounts.
     */
    public function broadcastWhen(): bool
    {
        return $this->user->is_active ?? true;
    }
}   