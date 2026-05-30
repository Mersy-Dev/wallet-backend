<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWalletFunding;
use App\Services\PaystackService;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class PaystackController extends Controller
{
    public function __construct(
        private PaystackService $paystackService,
    ) {}

    // -----------------------------------------------
    // INITIATE PAYMENT
    // POST /api/v1/payments/paystack/initiate
    // -----------------------------------------------

    public function initiate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'       => ['required', 'numeric', 'min:100'],
            'callback_url' => ['nullable', 'url'],
        ]);

        $user = $request->user();

        if ($user->wallet->is_frozen) {
            return response()->json([
                'success' => false,
                'message' => 'Your wallet is frozen. Contact support.',
            ], 403);
        }

        $result = $this->paystackService->initiatePayment(
            user: $user,
            amount: $data['amount'],
            callbackUrl: $data['callback_url'] ?? config('app.frontend_url') . '/wallet/fund/callback',
            metadata: [
                'type'    => 'wallet_funding',
                'user_id' => $user->id,
            ]
        );

        AuditLog::record(
            'payment.initiated',
            $user->id,
            "Payment initiated: ₦{$data['amount']} — ref: {$result['reference']}",
            $request
        );

        return response()->json([
            'success' => true,
            'message' => 'Payment session created.',
            'data'    => [
                'authorization_url' => $result['authorization_url'],
                'reference'         => $result['reference'],
                'amount'            => $data['amount'],
            ],
        ]);
    }

    // -----------------------------------------------
    // WEBHOOK — Paystack notifies us of payment status
    // POST /api/v1/payments/paystack/webhook
    // Protected by VerifyPaystackWebhook middleware
    // -----------------------------------------------

    public function webhook(Request $request): Response
    {
        $payload = $request->all();
        $event   = $payload['event'] ?? null;

        \Log::info('Paystack Webhook received', ['event' => $event]);

        match ($event) {
            'charge.success' => $this->handleChargeSuccess($payload),
            'transfer.success' => $this->handleTransferSuccess($payload),
            'transfer.failed'  => $this->handleTransferFailed($payload),
            'transfer.reversed' => $this->handleTransferReversed($payload),
            default => \Log::info("Unhandled Paystack event: {$event}"),
        };

        // Always return 200 to Paystack so they don't retry
        return response('OK', 200);
    }

    // -----------------------------------------------
    // HANDLE SUCCESSFUL CHARGE (wallet funding)
    // -----------------------------------------------

    private function handleChargeSuccess(array $payload): void
    {
        $data      = $payload['data'];
        $reference = $data['reference'];
        $amountKobo = $data['amount'];  // Paystack sends in kobo
        $amount    = $amountKobo / 100;
        $email     = $data['customer']['email'];
        $metadata  = $data['metadata'] ?? [];

        // Dispatch job to process funding asynchronously
        ProcessWalletFunding::dispatch([
            'reference' => $reference,
            'amount'    => $amount,
            'email'     => $email,
            'metadata'  => $metadata,
            'gateway_response' => $data,
        ]);
    }

    // -----------------------------------------------
    // HANDLE TRANSFER SUCCESS (withdrawal processed)
    // -----------------------------------------------

    private function handleTransferSuccess(array $payload): void
    {
        $data      = $payload['data'];
        $reference = $data['reference'];

        \App\Jobs\ProcessWithdrawal::dispatch([
            'reference' => $reference,
            'status'    => 'success',
            'data'      => $data,
        ]);
    }

    // -----------------------------------------------
    // HANDLE TRANSFER FAILED (withdrawal failed)
    // -----------------------------------------------

    private function handleTransferFailed(array $payload): void
    {
        $data      = $payload['data'];
        $reference = $data['reference'];

        \App\Jobs\ProcessWithdrawal::dispatch([
            'reference' => $reference,
            'status'    => 'failed',
            'data'      => $data,
        ]);
    }

    // -----------------------------------------------
    // HANDLE TRANSFER REVERSED
    // -----------------------------------------------

    private function handleTransferReversed(array $payload): void
    {
        $reference = $payload['data']['reference'];

        \App\Jobs\ProcessWithdrawal::dispatch([
            'reference' => $reference,
            'status'    => 'reversed',
            'data'      => $payload['data'],
        ]);
    }
}