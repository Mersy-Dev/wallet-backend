<?php

namespace App\Http\Controllers;

use App\Services\TransferService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class TransferController extends Controller
{
    public function __construct(
        private TransferService $transferService,
    ) {}

    // -----------------------------------------------
    // LOOK UP RECIPIENT BEFORE SENDING
    // POST /api/v1/transfer/lookup
    // -----------------------------------------------

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string'], // email or phone
        ]);

        $recipient = $this->transferService->findRecipient($data['identifier']);

        // Never expose sensitive info — only what sender needs to confirm
        return response()->json([
            'success' => true,
            'data'    => [
                'id'     => $recipient->id,
                'name'   => $recipient->name,
                'email'  => $this->maskEmail($recipient->email),
                'phone'  => $this->maskPhone($recipient->phone),
            ],
        ]);
    }

    // -----------------------------------------------
    // SEND MONEY
    // POST /api/v1/transfer
    // -----------------------------------------------

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipient_id'    => ['required', 'integer', 'exists:users,id'],
            'amount'          => ['required', 'numeric', 'min:10'],
            'description'     => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $sender    = $request->user();
        $recipient = \App\Models\User::findOrFail($data['recipient_id']);

        // Use provided idempotency key or generate one
        $idempotencyKey = $data['idempotency_key']
            ?? 'TRF-' . $sender->id . '-' . Str::uuid();

        $result = $this->transferService->send(
            $sender,
            $recipient,
            (float) $data['amount'],
            $data['description'] ?? '',
            $idempotencyKey
        );

        $statusCode = $result['duplicate'] ? 200 : 201;

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data'    => [
                'transaction'  => $result['transaction'],
                'amount'       => $result['amount'],
                'fee'          => $result['fee'],
                'duplicate'    => $result['duplicate'],
            ],
        ], $statusCode);
    }

    // -----------------------------------------------
    // MASK HELPERS — Protect privacy in lookup
    // -----------------------------------------------

    private function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email);
        $masked = substr($local, 0, 2) . str_repeat('*', max(strlen($local) - 2, 3));
        return $masked . '@' . $domain;
    }

    private function maskPhone(string $phone): string
    {
        return substr($phone, 0, 4) . str_repeat('*', strlen($phone) - 7) . substr($phone, -3);
    }
}