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
    // SHOW WALLET
    // GET /api/v1/wallet
    // -----------------------------------------------

    public function show(Request $request): JsonResponse
    {
        $user   = $request->user();
        $wallet = $user->wallet;

        if (!$wallet) {
            return response()->json([
                'success' => false,
                'message' => 'Wallet not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'wallet' => [
                    'id'             => $wallet->id,
                    'balance'        => $wallet->balance,
                    'ledger_balance' => $wallet->ledger_balance,
                    'currency'       => $wallet->currency,
                    'daily_limit'    => $wallet->daily_limit,
                    'is_frozen'      => $wallet->is_frozen,
                    'formatted_balance' => '₦' . number_format($wallet->balance, 2),
                ],
            ],
        ]);
    }

    // -----------------------------------------------
    // INITIATE WALLET FUNDING
    // POST /api/v1/wallet/fund/initiate
    // -----------------------------------------------

    public function initiateFunding(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'        => ['required', 'numeric', 'min:100'],
            'callback_url'  => ['nullable', 'url'],
        ]);

        $user = $request->user();

        if ($user->wallet->is_frozen) {
            return response()->json([
                'success' => false,
                'message' => 'Your wallet is currently frozen. Contact support.',
            ], 403);
        }

        $result = $this->paystackService->initiatePayment(
            user: $user,
            amount: $data['amount'],
            callbackUrl: $data['callback_url'] ?? config('app.url') . '/wallet/fund/callback',
            metadata: ['type' => 'wallet_funding']
        );

        return response()->json([
            'success' => true,
            'message' => 'Payment initiated. Redirect the user to the authorization URL.',
            'data'    => [
                'authorization_url' => $result['authorization_url'],
                'reference'         => $result['reference'],
                'amount'            => $data['amount'],
            ],
        ]);
    }

    // -----------------------------------------------
    // VERIFY WALLET FUNDING (Manual check)
    // GET /api/v1/wallet/fund/verify/{reference}
    // -----------------------------------------------

    public function verifyFunding(Request $request, string $reference): JsonResponse
    {
        $user   = $request->user();
        $result = $this->paystackService->verifyPayment($reference);

        if ($result['status'] !== 'success') {
            return response()->json([
                'success' => false,
                'message' => 'Payment verification failed or payment is not yet complete.',
                'data'    => ['status' => $result['status']],
            ], 400);
        }

        // Check if already processed (idempotency)
        $alreadyProcessed = $this->transactionService->referenceExists($reference);

        if ($alreadyProcessed) {
            return response()->json([
                'success' => true,
                'message' => 'Payment was already processed.',
                'data'    => [
                    'reference' => $reference,
                    'balance'   => $user->wallet->balance,
                ],
            ]);
        }

        // Credit wallet
        $transaction = $this->walletService->creditFromPaystack($user, $result);

        return response()->json([
            'success' => true,
            'message' => '₦' . number_format($result['amount'], 2) . ' has been added to your wallet.',
            'data'    => [
                'transaction' => $transaction,
                'new_balance' => $user->wallet->fresh()->balance,
            ],
        ]);
    }

    // -----------------------------------------------
    // WITHDRAW FROM WALLET
    // POST /api/v1/wallet/withdraw
    // -----------------------------------------------

    public function withdraw(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'          => ['required', 'numeric', 'min:100'],
            'bank_code'       => ['required', 'string'],
            'account_number'  => ['required', 'string', 'digits:10'],
            'account_name'    => ['required', 'string'],
            'narration'       => ['nullable', 'string', 'max:100'],
        ]);

        $user   = $request->user();
        $wallet = $user->wallet;

        if ($wallet->is_frozen) {
            return response()->json([
                'success' => false,
                'message' => 'Your wallet is frozen. Contact support.',
            ], 403);
        }

        $idempotencyKey = $request->header('Idempotency-Key');

        $result = $this->walletService->initiateWithdrawal(
            user: $user,
            amount: $data['amount'],
            bankDetails: [
                'bank_code'      => $data['bank_code'],
                'account_number' => $data['account_number'],
                'account_name'   => $data['account_name'],
                'narration'      => $data['narration'] ?? 'Wallet withdrawal',
            ],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'success' => true,
            'message' => '₦' . number_format($data['amount'], 2) . ' withdrawal initiated.',
            'data'    => $result,
        ]);
    }
}