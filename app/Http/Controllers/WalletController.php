<?php

namespace App\Http\Controllers;

use App\Services\WalletService;
use App\Services\PaystackService;
use App\Services\TransactionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class WalletController extends Controller
{
    public function __construct(
        private WalletService $walletService,
        private PaystackService $paystackService,
        private TransactionService $transactionService,
    ) {}

    // -----------------------------------------------
    // GET WALLET
    // GET /api/v1/wallet
    // -----------------------------------------------

    public function show(Request $request): JsonResponse
    {
        $user    = $request->user();
        $summary = $this->walletService->getWalletSummary($user);

        return response()->json([
            'success' => true,
            'data'    => $summary,
        ]);
    }

    // -----------------------------------------------
    // INITIATE WALLET FUNDING
    // POST /api/v1/wallet/fund/initiate
    // -----------------------------------------------

    public function initiateFunding(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:100', 'max:5000000'],
        ]);

        $user = $request->user();

        if ($user->wallet->is_frozen) {
            return response()->json([
                'success' => false,
                'message' => 'Your wallet is frozen. Contact support.',
            ], 403);
        }

        $result = $this->paystackService->initiateWalletFunding(
            $user,
            (float) $data['amount']
        );

        return response()->json([
            'success' => true,
            'message' => 'Payment initialized. Redirect user to payment URL.',
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // VERIFY WALLET FUNDING (after redirect back)
    // GET /api/v1/wallet/fund/verify/{reference}
    // -----------------------------------------------

    public function verifyFunding(Request $request, string $reference): JsonResponse
    {
        $result = $this->paystackService->verifyPayment($reference);

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => [
                'amount'       => $result['amount'] ?? null,
                'transaction'  => $result['transaction'] ?? null,
                'already_done' => $result['already_done'],
            ],
        ]);
    }

    // -----------------------------------------------
    // INITIATE WITHDRAWAL
    // POST /api/v1/wallet/withdraw
    // -----------------------------------------------

    public function withdraw(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'         => ['required', 'numeric', 'min:100'],
            'account_number' => ['required', 'string', 'digits:10'],
            'bank_code'      => ['required', 'string'],
            'account_name'   => ['required', 'string'],
        ]);

        $user = $request->user();

        $result = $this->paystackService->initiateWithdrawal(
            $user,
            (float) $data['amount'],
            $data['account_number'],
            $data['bank_code'],
            $data['account_name']
        );

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => [
                'reference'   => $result['reference'],
                'amount'      => $result['amount'],
                'transaction' => $result['transaction'],
            ],
        ]);
    }

    // -----------------------------------------------
    // GET BANK LIST
    // GET /api/v1/wallet/banks
    // -----------------------------------------------

    public function getBanks(): JsonResponse
    {
        $banks = $this->paystackService->getBanks();

        return response()->json([
            'success' => true,
            'data'    => $banks,
        ]);
    }

    // -----------------------------------------------
    // RESOLVE ACCOUNT NUMBER
    // POST /api/v1/wallet/resolve-account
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
}