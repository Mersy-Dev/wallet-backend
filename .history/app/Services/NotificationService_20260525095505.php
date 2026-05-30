<?php

namespace App\Services;

use App\Models\User;
use App\Models\Transaction;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Events\WalletFunded;


class NotificationService
{
    // -----------------------------------------------
    // TRANSFER NOTIFICATIONS
    // Notify both sender and receiver
    // -----------------------------------------------

    public function sendTransferNotification(
        User $sender,
        User $receiver,
        float $amount,
        Transaction $transaction
    ): void {
        $formatted = '₦' . number_format($amount, 2);

        // Notify sender (debit alert)
        $this->createInApp($sender, [
            'title'   => 'Transfer Sent',
            'message' => "You sent {$formatted} to {$receiver->name}. Ref: {$transaction->reference}",
            'type'    => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'reference'      => $transaction->reference,
                'direction'      => 'debit',
                'amount'         => $amount,
            ],
        ]);

        // Notify receiver (credit alert)
        $this->createInApp($receiver, [
            'title'   => 'Money Received',
            'message' => "You received {$formatted} from {$sender->name}. Ref: {$transaction->reference}",
            'type'    => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'reference'      => $transaction->reference,
                'direction'      => 'credit',
                'amount'         => $amount,
            ],
        ]);

        // SMS to sender
        $this->sendSms(
            $sender->phone,
            "DEBIT: {$formatted} sent to {$receiver->name}. " .
            "Balance: ₦" . number_format($sender->wallet->balance, 2) . ". " .
            "Ref: {$transaction->reference}"
        );

        // SMS to receiver
        $this->sendSms(
            $receiver->phone,
            "CREDIT: {$formatted} received from {$sender->name}. " .
            "Balance: ₦" . number_format($receiver->wallet->balance, 2) . ". " .
            "Ref: {$transaction->reference}"
        );
    }

    // -----------------------------------------------
    // WALLET FUNDING NOTIFICATION
    // -----------------------------------------------

    public function sendFundingNotification(
        User $user,
        float $amount,
        Transaction $transaction
    ): void {
        $formatted = '₦' . number_format($amount, 2);

        $this->createInApp($user, [
            'title'   => 'Wallet Funded',
            'message' => "Your wallet has been credited with {$formatted}. " .
                         "New balance: ₦" . number_format($user->wallet->balance, 2),
            'type'    => 'transaction',
            'metadata' => [
                'transaction_id' => $transaction->id,
                'reference'      => $transaction->reference,
                'amount'         => $amount,
            ],
        ]);

        $this->sendSms(
            $user->phone,
            "CREDIT: {$formatted} added to your Digital Wallet. " .
            "Balance: ₦" . number_format($user->wallet->balance, 2) . ". " .
            "Ref: {$transaction->reference}"
        );
    }

    // -----------------------------------------------
    // BILL PAYMENT NOTIFICATION
    // -----------------------------------------------

    public function sendBillPaymentNotification(
        User $user,
        string $billType,
        float $amount,
        string $beneficiary
    ): void {
        $formatted = '₦' . number_format($amount, 2);

        $this->createInApp($user, [
            'title'   => "{$billType} Payment Successful",
            'message' => "{$formatted} {$billType} payment for {$beneficiary} was successful.",
            'type'    => 'transaction',
            'metadata' => ['bill_type' => $billType, 'amount' => $amount],
        ]);

        $this->sendSms(
            $user->phone,
            "SUCCESS: {$formatted} {$billType} for {$beneficiary} processed. " .
            "Balance: ₦" . number_format($user->wallet->balance, 2)
        );
    }

    // -----------------------------------------------
    // ELECTRICITY TOKEN NOTIFICATION
    // -----------------------------------------------

    public function sendElectricityNotification(
        User $user,
        float $amount,
        string $meterNumber,
        ?string $token
    ): void {
        $formatted = '₦' . number_format($amount, 2);
        $tokenLine = $token ? " Token: {$token}" : '';

        $this->createInApp($user, [
            'title'   => 'Electricity Payment Successful',
            'message' => "{$formatted} electricity payment for meter {$meterNumber} was successful.{$tokenLine}",
            'type'    => 'transaction',
            'metadata' => ['meter' => $meterNumber, 'token' => $token],
        ]);

        $this->sendSms(
            $user->phone,
            "SUCCESS: {$formatted} electricity for {$meterNumber}.{$tokenLine} " .
            "Balance: ₦" . number_format($user->wallet->balance, 2)
        );
    }

    // -----------------------------------------------
    // BUDGET ALERT NOTIFICATION
    // -----------------------------------------------

    public function sendBudgetAlert(User $user, string $budgetTitle, float $percentage): void
    {
        $percentFormatted = number_format($percentage, 1);
        $isExceeded = $percentage >= 100;

        $title   = $isExceeded ? 'Budget Exceeded!' : 'Budget Alert';
        $message = $isExceeded
            ? "You have exceeded your \"{$budgetTitle}\" budget."
            : "You've used {$percentFormatted}% of your \"{$budgetTitle}\" budget.";

        $this->createInApp($user, [
            'title'   => $title,
            'message' => $message,
            'type'    => 'budget_alert',
            'metadata' => ['budget_title' => $budgetTitle, 'percentage' => $percentage],
        ]);

        if ($isExceeded) {
            $this->sendSms(
                $user->phone,
                "BUDGET ALERT: You have exceeded your \"{$budgetTitle}\" budget. Review your spending."
            );
        }
    }

    // -----------------------------------------------
    // SAVINGS GOAL NOTIFICATION
    // -----------------------------------------------

    public function sendSavingsNotification(User $user, string $goalTitle, string $event): void
    {
        $messages = [
            'funded'    => "Your savings goal \"{$goalTitle}\" has been funded.",
            'completed' => "Congratulations! You've completed your savings goal \"{$goalTitle}\"! 🎉",
            'withdrawn' => "You've withdrawn from your savings goal \"{$goalTitle}\".",
        ];

        $this->createInApp($user, [
            'title'   => 'Savings Update',
            'message' => $messages[$event] ?? "Savings goal \"{$goalTitle}\" updated.",
            'type'    => 'savings',
            'metadata' => ['goal_title' => $goalTitle, 'event' => $event],
        ]);
    }

    // -----------------------------------------------
    // OTP NOTIFICATION
    // -----------------------------------------------

    public function sendOtp(User $user, string $code, string $purpose): void
    {
        $purposes = [
            'phone_verify' => 'verify your phone number',
            'login'        => 'complete your login',
            'withdrawal'   => 'confirm your withdrawal',
            'pin_reset'    => 'reset your PIN',
        ];

        $purposeText = $purposes[$purpose] ?? 'complete this action';

        $this->sendSms(
            $user->phone,
            "Your Digital Wallet OTP to {$purposeText} is: {$code}. " .
            "Valid for 10 minutes. Do not share this code with anyone."
        );
    }

    // -----------------------------------------------
    // REFERRAL NOTIFICATION
    // -----------------------------------------------

    public function sendReferralNotification(User $referrer, User $referred, float $reward): void
    {
        $formatted = '₦' . number_format($reward, 2);

        $this->createInApp($referrer, [
            'title'   => 'Referral Reward',
            'message' => "{$referred->name} joined using your referral code. You earned {$formatted}!",
            'type'    => 'referral',
            'metadata' => ['referred_user' => $referred->name, 'reward' => $reward],
        ]);

        $this->sendSms(
            $referrer->phone,
            "REWARD: {$formatted} credited to your wallet. {$referred->name} joined using your referral!"
        );
    }

    // -----------------------------------------------
    // CREATE IN-APP NOTIFICATION
    // -----------------------------------------------

    public function createInApp(User $user, array $data): UserNotification
    {
        return UserNotification::create([
            'user_id'  => $user->id,
            'title'    => $data['title'],
            'message'  => $data['message'],
            'type'     => $data['type'] ?? 'system',
            'metadata' => $data['metadata'] ?? null,
            'is_read'  => false,
        ]);
    }

    // -----------------------------------------------
    // SEND SMS VIA TERMII
    // -----------------------------------------------

    public function sendSms(string $phone, string $message): void
    {
        if (empty($phone)) return;

        // Normalize phone number to international format
        $phone = $this->normalizePhone($phone);

        try {
            Http::post(config('services.termii.base_url') . '/sms/send', [
                'to'      => $phone,
                'from'    => config('services.termii.sender_id'),
                'sms'     => $message,
                'type'    => 'plain',
                'channel' => 'generic',
                'api_key' => config('services.termii.api_key'),
            ]);
        } catch (\Exception $e) {
            // SMS failure should never crash the app
            Log::warning("SMS send failed to {$phone}: " . $e->getMessage());
        }
    }

    // -----------------------------------------------
    // NORMALIZE PHONE TO +234 FORMAT
    // -----------------------------------------------

    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/\D/', '', $phone);

        if (str_starts_with($phone, '0')) {
            $phone = '234' . substr($phone, 1);
        }

        if (!str_starts_with($phone, '234')) {
            $phone = '234' . $phone;
        }

        return $phone;
    }




// -----------------------------------------------
// BROADCAST BALANCE UPDATE VIA PUSHER
// Called after any transaction that changes balance
// -----------------------------------------------
public function broadcastBalanceUpdate(User $user, float $newBalance): void
{
    try {
        // Fire a lightweight balance-only broadcast
        // Frontend listens and updates wallet card instantly
        \Illuminate\Support\Facades\Broadcast::channel(
            'wallet.' . $user->id,
            fn() => true
        );

        event(new \App\Events\WalletFunded(
            user:        $user,
            transaction: $user->wallet->transactions()->latest()->first()
                ?? new \App\Models\Transaction(),
            newBalance:  $newBalance,
            amount:      0, // 0 means it's just a balance sync, not a new funding
        ));
    } catch (\Exception $e) {
        // Broadcasting failure must never crash the app
        \Log::warning("broadcastBalanceUpdate failed: " . $e->getMessage());
    }
}
}