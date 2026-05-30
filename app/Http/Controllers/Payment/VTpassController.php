<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Services\VTpassService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class VTpassController extends Controller
{
    public function __construct(
        private VTpassService $vtpassService,
    ) {}

    // -----------------------------------------------
    // BUY AIRTIME
    // POST /api/v1/bills/airtime
    // -----------------------------------------------

    public function buyAirtime(Request $request): JsonResponse
    {
        $data = $request->validate([
            'network'      => ['required', 'string', 'in:mtn,glo,airtel,9mobile'],
            'phone'        => ['required', 'string', 'digits:11'],
            'amount'       => ['required', 'numeric', 'min:50', 'max:50000'],
        ]);

        $user           = $request->user();
        $idempotencyKey = $request->header('Idempotency-Key');

        if (!$idempotencyKey) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key header is required.',
            ], 422);
        }

        $result = $this->vtpassService->purchaseAirtime(
            user: $user,
            network: $data['network'],
            phone: $data['phone'],
            amount: $data['amount'],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'success' => true,
            'message' => '₦' . number_format($data['amount'], 2) . ' airtime purchased for ' . $data['phone'],
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // BUY DATA
    // POST /api/v1/bills/data
    // -----------------------------------------------

    public function buyData(Request $request): JsonResponse
    {
        $data = $request->validate([
            'network'    => ['required', 'string', 'in:mtn,glo,airtel,9mobile'],
            'phone'      => ['required', 'string', 'digits:11'],
            'plan_id'    => ['required', 'string'],  // VTpass variation code
            'amount'     => ['required', 'numeric', 'min:100'],
        ]);

        $user           = $request->user();
        $idempotencyKey = $request->header('Idempotency-Key');

        if (!$idempotencyKey) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key header is required.',
            ], 422);
        }

        $result = $this->vtpassService->purchaseData(
            user: $user,
            network: $data['network'],
            phone: $data['phone'],
            planId: $data['plan_id'],
            amount: $data['amount'],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'success' => true,
            'message' => 'Data bundle purchased successfully for ' . $data['phone'],
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // PAY ELECTRICITY BILL
    // POST /api/v1/bills/electricity
    // -----------------------------------------------

    public function payElectricity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'disco'         => ['required', 'string'],  // e.g. ikeja-electric
            'meter_number'  => ['required', 'string'],
            'meter_type'    => ['required', 'string', 'in:prepaid,postpaid'],
            'amount'        => ['required', 'numeric', 'min:500'],
        ]);

        $user           = $request->user();
        $idempotencyKey = $request->header('Idempotency-Key');

        if (!$idempotencyKey) {
            return response()->json([
                'success' => false,
                'message' => 'Idempotency-Key header is required.',
            ], 422);
        }

        $result = $this->vtpassService->payElectricity(
            user: $user,
            disco: $data['disco'],
            meterNumber: $data['meter_number'],
            meterType: $data['meter_type'],
            amount: $data['amount'],
            idempotencyKey: $idempotencyKey
        );

        return response()->json([
            'success' => true,
            'message' => 'Electricity payment of ₦' . number_format($data['amount'], 2) . ' processed.',
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // VALIDATE METER NUMBER
    // GET /api/v1/bills/electricity/validate/{meter}
    // -----------------------------------------------

    public function validateMeter(Request $request, string $meter): JsonResponse
    {
        $request->validate([
            'disco'      => ['required', 'string'],
            'meter_type' => ['required', 'string', 'in:prepaid,postpaid'],
        ]);

        $result = $this->vtpassService->validateMeter(
            disco: $request->query('disco'),
            meterNumber: $meter,
            meterType: $request->query('meter_type')
        );

        return response()->json([
            'success' => true,
            'data'    => $result,
        ]);
    }

    // -----------------------------------------------
    // GET DATA PLANS
    // GET /api/v1/bills/data/plans?network=mtn
    // -----------------------------------------------

    public function getDataPlans(Request $request): JsonResponse
    {
        $request->validate([
            'network' => ['required', 'string', 'in:mtn,glo,airtel,9mobile'],
        ]);

        $plans = $this->vtpassService->getDataPlans($request->query('network'));

        return response()->json([
            'success' => true,
            'data'    => ['plans' => $plans],
        ]);
    }
}