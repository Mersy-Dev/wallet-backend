<?php

namespace App\Events;

use App\Models\User;
use App\Models\Transaction;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MoneyTransferred implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly User        $sender,
        public readonly User        $recipient,
        public readonly Transaction $debitTransaction,   // sender's record
        public readonly Transaction $creditTransaction,  // recipient's record
        public readonly float       $amount,
        public readonly float       $senderNewBalance,
        public readonly float       $recipientNewBalance,
    ) {}

    // -----------------------------------------------
    // BROADCAST ON BOTH SENDER AND RECIPIENT CHANNELS
    // Both users' UIs update in real-time
    // -----------------------------------------------

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("wallet.{$this->sender->id}"),
            new PrivateChannel("wallet.{$this->recipient->id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'money.transferred';
    }

    /**
     * Each channel receives context relevant to that user.
     * Pusher sends the same payload to both channels,
     * so we include both perspectives — the frontend
     * filters by matching user ID.
     */
    public function broadcastWith(): array
    {
        return [
            'event'  => 'money.transferred',
            'amount' => $this->amount,
            'formatted_amount' => '₦' . number_format($this->amount, 2),

            'sender' => [
                'id'          => $this->sender->id,
                'name'        => $this->sender->name,
                'new_balance' => $this->senderNewBalance,
            ],
            'recipient' => [
                'id'          => $this->recipient->id,
                'name'        => $this->recipient->name,
                'new_balance' => $this->recipientNewBalance,
            ],

            'debit_reference'  => $this->debitTransaction->reference,
            'credit_reference' => $this->creditTransaction->reference,
            'timestamp'        => now()->toIso8601String(),
        ];
    }
}