<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TransferService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class TransferController extends Controller
{
    public function __construct(
        private TransferService $transferService,
    ) {}

    // -----------------------------------------------
    // SEND MONEY
    // POST /api/v1/transfer
    // -----------------------------------------------

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipient_identifier' => ['required', 'string'],  // email or phone
            'amount'               => ['required', 'numeric', 'min:50'],
            'narration'            => ['nullable', 'string', 'max:100'],
            'pin'                  => ['required', 'digits:4'],
        ]);

        $sender         = $request->user();
        $idempotencyKey = $request->header('Idempotency-Key');

        if (!$idempotencyKey) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key header is required.',
            ], 422);
        }

        // Resolve recipient
        $recipient = User::where('email', $data['recipient_identifier'])
            ->orWhere('phone', $data['recipient_identifier'])
            ->first();

        if (!$recipient) {
            return response()->json([
                'success' => false,
                'message' => 'Recipient not found. Check the email or phone number.',
            ], 404);
        }

        if ($recipient->id === $sender->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot transfer money to yourself.',
            ], 422);
        }

        $result = $this->transferService->send(
            sender: $sender,
            recipient: $recipient,
            amount: $data['amount'],
            narration: $data['narration'] ?? "Transfer to {$recipient->name}",
            pin: $data['pin'],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'success' => true,
            'message' => '₦' . number_format($data['amount'], 2) . ' sent to ' . $recipient->name . ' successfully.',
            'data'    => [
                'transaction'  => $result['transaction'],
                'new_balance'  => $result['new_balance'],
                'recipient'    => [
                    'name'  => $recipient->name,
                    'email' => $recipient->email,
                    'phone' => $recipient->phone,
                ],
            ],
        ]);
    }

    // -----------------------------------------------
    // LOOKUP RECIPIENT BEFORE TRANSFER
    // GET /api/v1/transfer/lookup?identifier=xxx
    // -----------------------------------------------

    public function lookup(Request $request): JsonResponse
    {
        $request->validate([
            'identifier' => ['required', 'string'],
        ]);

        $recipient = User::where('email', $request->identifier)
            ->orWhere('phone', $request->identifier)
            ->first(['id', 'name', 'email', 'phone', 'kyc_status']);

        if (!$recipient) {
            return response()->json([
                'success' => false,
                'message' => 'No user found with that email or phone number.',
            ], 404);
        }

        if ($recipient->id === $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot transfer to yourself.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'recipient' => [
                    'name'       => $recipient->name,
                    'email'      => $recipient->email,
                    'phone'      => $recipient->phone,
                    'kyc_status' => $recipient->kyc_status,
                ],
            ],
        ]);
    }
}