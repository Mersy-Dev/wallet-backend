<?php

namespace App\Services;

use App\Models\User;
use App\Models\Wallet;
use App\Models\AuditLog;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Exception;

class WalletService
{
    // -----------------------------------------------
    // CREATE WALLET
    // Called automatically when user registers
    // -----------------------------------------------

    public function createWallet(User $user): Wallet
    {
        if ($user->wallet) {
            return $user->wallet;
        }

        $wallet = Wallet::create([
            'user_id'               => $user->id,
            'balance'               => 0.00,
            'ledger_balance'        => 0.00,
            'currency'              => 'NGN',
            'daily_limit'           => config('wallet.daily_limit', 50000),
            'single_transfer_limit' => config('wallet.single_transfer_limit', 200000),
            'is_frozen'             => false,
        ]);

        AuditLog::record(
            'wallet.created',
            $user->id,
            "Wallet created for user: {$user->email}"
        );

        return $wallet;
    }

    // -----------------------------------------------
    // CREDIT WALLET (add money)
    // Used after Paystack webhook confirms payment
    // -----------------------------------------------

    public function creditWallet(
        Wallet $wallet,
        float $amount,
        string $description = 'Wallet credit',
        array $metadata = []
    ): Wallet {
        if ($amount <= 0) {
            throw new Exception('Credit amount must be greater than zero.');
        }

        $wallet->increment('balance', $amount);
        $wallet->increment('ledger_balance', $amount);
        $wallet->refresh();

        AuditLog::record(
            'wallet.credited',
            $wallet->user_id,
            "Wallet credited ₦{$amount}. New balance: ₦{$wallet->balance}",
            $metadata
        );

        return $wallet;
    }

    // -----------------------------------------------
    // DEBIT WALLET (remove money)
    // Used for transfers, withdrawals, bill payments
    // -----------------------------------------------

    public function debitWallet(
        Wallet $wallet,
        float $amount,
        string $description = 'Wallet debit',
        array $metadata = []
    ): Wallet {
        if ($amount <= 0) {
            throw new Exception('Debit amount must be greater than zero.');
        }

        if (!$wallet->hasSufficientBalance($amount)) {
            throw new Exception('Insufficient wallet balance.');
        }

        if ($wallet->isFrozen()) {
            throw new Exception('Wallet is frozen. Contact support.');
        }

        $wallet->decrement('balance', $amount);
        $wallet->decrement('ledger_balance', $amount);
        $wallet->refresh();

        AuditLog::record(
            'wallet.debited',
            $wallet->user_id,
            "Wallet debited ₦{$amount}. New balance: ₦{$wallet->balance}",
            $metadata
        );

        return $wallet;
    }

    // -----------------------------------------------
    // FREEZE WALLET
    // -----------------------------------------------

    public function freezeWallet(Wallet $wallet, string $reason): Wallet
    {
        $wallet->update([
            'is_frozen'    => true,
            'freeze_reason' => $reason,
        ]);

        AuditLog::record(
            'wallet.frozen',
            $wallet->user_id,
            "Wallet frozen. Reason: {$reason}"
        );

        return $wallet;
    }

    // -----------------------------------------------
    // UNFREEZE WALLET
    // -----------------------------------------------

    public function unfreezeWallet(Wallet $wallet): Wallet
    {
        $wallet->update([
            'is_frozen'    => false,
            'freeze_reason' => null,
        ]);

        AuditLog::record(
            'wallet.unfrozen',
            $wallet->user_id,
            'Wallet unfrozen.'
        );

        return $wallet;
    }

    // -----------------------------------------------
    // VALIDATE TRANSACTION
    // Run all checks before allowing any money movement
    // -----------------------------------------------

    public function validateTransaction(
        Wallet $wallet,
        float $amount,
        string $type = 'transfer'
    ): void {
        if ($wallet->isFrozen()) {
            throw new Exception('Your wallet is currently frozen. Please contact support.');
        }

        if ($amount <= 0) {
            throw new Exception('Amount must be greater than zero.');
        }

        if (in_array($type, ['transfer', 'withdrawal', 'bill_payment'])) {
            if (!$wallet->hasSufficientBalance($amount)) {
                throw new Exception('Insufficient balance.');
            }

            if (!$wallet->isWithinSingleLimit($amount)) {
                throw new Exception(
                    "Amount exceeds single transaction limit of ₦" .
                    number_format($wallet->single_transfer_limit, 2)
                );
            }

            if (!$wallet->isWithinDailyLimit($amount)) {
                throw new Exception(
                    "Amount exceeds daily transaction limit of ₦" .
                    number_format($wallet->daily_limit, 2)
                );
            }
        }
    }

    // -----------------------------------------------
    // GET WALLET SUMMARY
    // -----------------------------------------------

    public function getWalletSummary(User $user): array
    {
        $wallet = $user->wallet;

        $totalIn = Transaction::where('receiver_id', $user->id)
            ->where('status', 'success')
            ->whereIn('type', ['deposit', 'transfer'])
            ->thisMonth()
            ->sum('amount');

        $totalOut = Transaction::where('sender_id', $user->id)
            ->where('status', 'success')
            ->whereIn('type', ['transfer', 'withdrawal', 'bill_payment'])
            ->thisMonth()
            ->sum('amount');

        return [
            'balance'          => $wallet->balance,
            'ledger_balance'   => $wallet->ledger_balance,
            'currency'         => $wallet->currency,
            'is_frozen'        => $wallet->is_frozen,
            'daily_limit'      => $wallet->daily_limit,
            'monthly_in'       => $totalIn,
            'monthly_out'      => $totalOut,
            'formatted_balance' => $wallet->formatted_balance,
        ];
    }
}