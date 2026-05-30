<?php

namespace App\Services;

use App\Models\User;
use App\Models\Transaction;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Exception;

class VTpassService
{
    private string $apiKey;
    private string $publicKey;
    private string $secretKey;
    private string $baseUrl;

    public function __construct(
        private WalletService $walletService,
        private TransactionService $transactionService,
        private NotificationService $notificationService,
    ) {
        $this->apiKey    = config('services.vtpass.api_key');
        $this->publicKey = config('services.vtpass.public_key');
        $this->secretKey = config('services.vtpass.secret_key');
        $this->baseUrl   = config('services.vtpass.base_url');
    }

    // -----------------------------------------------
    // BUY AIRTIME
    // -----------------------------------------------

    public function buyAirtime(
        User $user,
        string $network,   // MTN, GLO, AIRTEL, 9MOBILE
        string $phone,
        float $amount
    ): array {
        if ($amount < 50) {
            throw new Exception('Minimum airtime amount is ₦50.');
        }

        if ($amount > 50000) {
            throw new Exception('Maximum airtime amount is ₦50,000.');
        }

        $serviceId = $this->getAirtimeServiceId($network);
        $reference = 'AT-' . strtoupper(Str::random(12));

        $wallet = $user->wallet;
        $this->walletService->validateTransaction($wallet, $amount, 'bill_payment');

        // Debit wallet first
        $balanceBefore = $wallet->balance;
        $this->walletService->debitWallet($wallet, $amount, "Airtime purchase - {$network}");
        $wallet->refresh();

        // Record pending transaction
        $transaction = $this->transactionService->createRecord($wallet, [
            'sender_id'      => $user->id,
            'type'           => 'bill_payment',
            'amount'         => $amount,
            'fee'            => 0,
            'balance_before' => $balanceBefore,
            'balance_after'  => $wallet->balance,
            'status'         => 'pending',
            'gateway'        => 'vtpass',
            'gateway_reference' => $reference,
            'description'    => "{$network} airtime for {$phone}",
            'metadata'       => [
                'category' => 'airtime',
                'network'  => $network,
                'phone'    => $phone,
            ],
        ]);

        // Call VTpass
        $response = $this->makeRequest('pay', [
            'request_id'  => $reference,
            'serviceID'   => $serviceId,
            'amount'      => $amount,
            'phone'       => $phone,
        ]);

        $status = $this->resolveVTpassStatus($response);

        if ($status === 'failed') {
            // Refund wallet
            $this->walletService->creditWallet($wallet, $amount, 'Airtime purchase failed — refund');
            $transaction->update(['status' => 'failed']);
            throw new Exception('Airtime purchase failed. Your wallet has been refunded.');
        }

        $transaction->update([
            'status'   => 'success',
            'metadata' => array_merge($transaction->metadata ?? [], [
                'vtpass_transaction_id' => $response['content']['transactions']['transactionId'] ?? null,
                'token'                 => $response['content']['transactions']['token'] ?? null,
            ]),
        ]);

        $this->notificationService->sendBillPaymentNotification($user, 'Airtime', $amount, $phone);

        AuditLog::record(
            'bill.airtime',
            $user->id,
            "Purchased {$network} airtime ₦{$amount} for {$phone}",
            ['reference' => $reference]
        );

        return [
            'message'     => "₦{$amount} {$network} airtime sent to {$phone}.",
            'transaction' => $transaction->fresh(),
        ];
    }

    // -----------------------------------------------
    // BUY DATA
    // -----------------------------------------------

    public function buyData(
        User $user,
        string $network,     // MTN, GLO, AIRTEL, 9MOBILE
        string $phone,
        string $variationCode, // e.g. mtn-10mb-100, glo-1gb-500
        float $amount
    ): array {
        $serviceId = $this->getDataServiceId($network);
        $reference = 'DT-' . strtoupper(Str::random(12));

        $wallet = $user->wallet;
        $this->walletService->validateTransaction($wallet, $amount, 'bill_payment');

        $balanceBefore = $wallet->balance;
        $this->walletService->debitWallet($wallet, $amount, "Data bundle - {$network}");
        $wallet->refresh();

        $transaction = $this->transactionService->createRecord($wallet, [
            'sender_id'      => $user->id,
            'type'           => 'bill_payment',
            'amount'         => $amount,
            'fee'            => 0,
            'balance_before' => $balanceBefore,
            'balance_after'  => $wallet->balance,
            'status'         => 'pending',
            'gateway'        => 'vtpass',
            'gateway_reference' => $reference,
            'description'    => "{$network} data for {$phone}",
            'metadata'       => [
                'category'       => 'data',
                'network'        => $network,
                'phone'          => $phone,
                'variation_code' => $variationCode,
            ],
        ]);

        $response = $this->makeRequest('pay', [
            'request_id'     => $reference,
            'serviceID'      => $serviceId,
            'billersCode'    => $phone,
            'variation_code' => $variationCode,
            'amount'         => $amount,
            'phone'          => $phone,
        ]);

        $status = $this->resolveVTpassStatus($response);

        if ($status === 'failed') {
            $this->walletService->creditWallet($wallet, $amount, 'Data purchase failed — refund');
            $transaction->update(['status' => 'failed']);
            throw new Exception('Data purchase failed. Your wallet has been refunded.');
        }

        $transaction->update(['status' => 'success']);

        $this->notificationService->sendBillPaymentNotification($user, 'Data', $amount, $phone);

        AuditLog::record('bill.data', $user->id, "{$network} data ₦{$amount} for {$phone}");

        return [
            'message'     => "Data bundle sent to {$phone} successfully.",
            'transaction' => $transaction->fresh(),
        ];
    }

    // -----------------------------------------------
    // PAY ELECTRICITY BILL
    // -----------------------------------------------

    public function payElectricity(
        User $user,
        string $disco,       // IKEDC, EKEDC, AEDC, etc.
        string $meterNumber,
        string $meterType,   // prepaid or postpaid
        float $amount
    ): array {
        if ($amount < 500) {
            throw new Exception('Minimum electricity payment is ₦500.');
        }

        $serviceId = $this->getElectricityServiceId($disco, $meterType);
        $reference = 'EL-' . strtoupper(Str::random(12));

        $wallet = $user->wallet;
        $this->walletService->validateTransaction($wallet, $amount, 'bill_payment');

        $balanceBefore = $wallet->balance;
        $this->walletService->debitWallet($wallet, $amount, "Electricity - {$disco}");
        $wallet->refresh();

        $transaction = $this->transactionService->createRecord($wallet, [
            'sender_id'      => $user->id,
            'type'           => 'bill_payment',
            'amount'         => $amount,
            'fee'            => 0,
            'balance_before' => $balanceBefore,
            'balance_after'  => $wallet->balance,
            'status'         => 'pending',
            'gateway'        => 'vtpass',
            'gateway_reference' => $reference,
            'description'    => "{$disco} electricity for meter {$meterNumber}",
            'metadata'       => [
                'category'     => 'electricity',
                'disco'        => $disco,
                'meter_number' => $meterNumber,
                'meter_type'   => $meterType,
            ],
        ]);

        $response = $this->makeRequest('pay', [
            'request_id'     => $reference,
            'serviceID'      => $serviceId,
            'billersCode'    => $meterNumber,
            'variation_code' => $meterType,
            'amount'         => $amount,
            'phone'          => $user->phone,
        ]);

        $status = $this->resolveVTpassStatus($response);

        if ($status === 'failed') {
            $this->walletService->creditWallet($wallet, $amount, 'Electricity payment failed — refund');
            $transaction->update(['status' => 'failed']);
            throw new Exception('Electricity payment failed. Your wallet has been refunded.');
        }

        $token = $response['content']['transactions']['token'] ?? null;

        $transaction->update([
            'status'   => 'success',
            'metadata' => array_merge($transaction->metadata ?? [], [
                'token' => $token, // electricity token for prepaid
            ]),
        ]);

        $this->notificationService->sendElectricityNotification($user, $amount, $meterNumber, $token);

        AuditLog::record('bill.electricity', $user->id, "{$disco} ₦{$amount} meter {$meterNumber}");

        return [
            'message'     => 'Electricity payment successful.',
            'token'       => $token,
            'transaction' => $transaction->fresh(),
        ];
    }

    // -----------------------------------------------
    // VALIDATE METER NUMBER
    // Check meter before payment
    // -----------------------------------------------

    public function validateMeter(
        string $meterNumber,
        string $disco,
        string $meterType
    ): array {
        $serviceId = $this->getElectricityServiceId($disco, $meterType);

        $response = $this->makeRequest('merchant-verify', [
            'billersCode' => $meterNumber,
            'serviceID'   => $serviceId,
            'type'        => $meterType,
        ]);

        if (isset($response['code']) && $response['code'] !== '000') {
            throw new Exception('Invalid meter number or DISCO.');
        }

        return [
            'meter_number' => $meterNumber,
            'customer_name' => $response['content']['Customer_Name'] ?? 'Unknown',
            'address'       => $response['content']['Address'] ?? '',
        ];
    }

    // -----------------------------------------------
    // GET DATA VARIATIONS (packages)
    // -----------------------------------------------

    public function getDataVariations(string $network): array
    {
        $serviceId = $this->getDataServiceId($network);

        $response = $this->makeRequest("service-variations?serviceID={$serviceId}", [], 'GET');

        return $response['content']['varations'] ?? [];
    }

    // -----------------------------------------------
    // PRIVATE HELPERS
    // -----------------------------------------------

    private function makeRequest(string $endpoint, array $data = [], string $method = 'POST'): array
    {
        $request = Http::withBasicAuth($this->publicKey, $this->secretKey)
            ->withHeaders(['api-key' => $this->apiKey]);

        $response = match (strtoupper($method)) {
            'GET'  => $request->get("{$this->baseUrl}/{$endpoint}"),
            default => $request->post("{$this->baseUrl}/{$endpoint}", $data),
        };

        if (!$response->successful()) {
            throw new Exception("VTpass API error: {$response->status()}");
        }

        return $response->json();
    }

    private function resolveVTpassStatus(array $response): string
    {
        $code = $response['code'] ?? '';

        return match ($code) {
            '000'   => 'success',
            '099'   => 'success', // pending delivery but charged
            default => 'failed',
        };
    }

    private function getAirtimeServiceId(string $network): string
    {
        return match (strtoupper($network)) {
            'MTN'    => 'mtn',
            'GLO'    => 'glo',
            'AIRTEL' => 'airtel',
            '9MOBILE' => 'etisalat',
            default  => throw new Exception("Unsupported network: {$network}"),
        };
    }

    private function getDataServiceId(string $network): string
    {
        return match (strtoupper($network)) {
            'MTN'    => 'mtn-data',
            'GLO'    => 'glo-data',
            'AIRTEL' => 'airtel-data',
            '9MOBILE' => 'etisalat-data',
            default  => throw new Exception("Unsupported network: {$network}"),
        };
    }

    private function getElectricityServiceId(string $disco, string $type): string
    {
        $map = [
            'IKEDC'  => ['prepaid' => 'ikeja-electric', 'postpaid' => 'ikeja-electric'],
            'EKEDC'  => ['prepaid' => 'eko-electric',   'postpaid' => 'eko-electric'],
            'AEDC'   => ['prepaid' => 'abuja-electric',  'postpaid' => 'abuja-electric'],
            'KEDCO'  => ['prepaid' => 'kano-electric',   'postpaid' => 'kano-electric'],
            'PHEDC'  => ['prepaid' => 'phed',            'postpaid' => 'phed'],
            'IBEDC'  => ['prepaid' => 'ibadan-electric', 'postpaid' => 'ibadan-electric'],
            'EEDC'   => ['prepaid' => 'enugu-electric',  'postpaid' => 'enugu-electric'],
        ];

        if (!isset($map[$disco][$type])) {
            throw new Exception("Unsupported DISCO or meter type: {$disco} {$type}");
        }

        return $map[$disco][$type];
    }
}