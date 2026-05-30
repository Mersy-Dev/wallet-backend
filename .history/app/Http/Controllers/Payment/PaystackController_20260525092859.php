<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Services\PaystackService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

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
            'amount' => ['required', 'numeric', 'min:100', 'max:5000000'],
        ]);

        $result = $this->paystackService->initiateWalletFunding(
            $request->user(),
            (float) $data['amount']
        );

        return response()->json([
            'success' => true,
            'message' => 'Payment initialized.',
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // HANDLE WEBHOOK
    // POST /api/v1/payments/paystack/webhook
    // Signature already verified by VerifyPaystackWebhook middleware
    // -----------------------------------------------

    public function webhook(Request $request): \Illuminate\Http\Response
    {
        $payload = $request->json()->all();

        try {
            $this->paystackService->handleWebhook($payload);
        } catch (\Exception $e) {
            \Log::error('Paystack webhook processing error: ' . $e->getMessage(), [
                'payload' => $payload,
            ]);
        }

        // Always return 200 to Paystack — even on error
        // Otherwise Paystack will keep retrying the same webhook
        return response('OK', 200);
    }

    // -----------------------------------------------
    // VERIFY PAYMENT (after redirect)
    // GET /api/v1/payments/paystack/verify/{reference}
    // -----------------------------------------------

    public function verify(Request $request, string $reference): JsonResponse
    {
        $result = $this->paystackService->verifyPayment($reference);

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // GET BANK LIST
    // GET /api/v1/payments/paystack/banks
    // -----------------------------------------------

    public function banks(): JsonResponse
    {
        $banks = $this->paystackService->getBanks();

        return response()->json([
            'success' => true,
            'data'    => $banks,
        ]);
    }

    // -----------------------------------------------
    // RESOLVE ACCOUNT NUMBER
    // POST /api/v1/payments/paystack/resolve-account
    // -----------------------------------------------

    public function resolveAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_number' => ['required', 'string', 'digits:10'],
            'bank_code'      => ['required', 'string'],
        ]);

        $result = $this->paystackService->resolveAccount(
            $data['account_number'],
            $data['bank_code']
        );

        return response()->json([
            'success' => true,
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // INITIATE WITHDRAWAL
    // POST /api/v1/payments/paystack/withdraw
    // -----------------------------------------------

    public function withdraw(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'         => ['required', 'numeric', 'min:100'],
            'account_number' => ['required', 'string', 'digits:10'],
            'bank_code'      => ['required', 'string'],
            'account_name'   => ['required', 'string'],
        ]);

        $result = $this->paystackService->initiateWithdrawal(
            $request->user(),
            (float) $data['amount'],
            $data['account_number'],
            $data['bank_code'],
            $data['account_name']
        );

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => $result,
        ]);
    }
}