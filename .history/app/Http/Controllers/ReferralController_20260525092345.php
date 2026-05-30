<?php

namespace App\Http\Controllers;

use App\Services\ReferralService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class ReferralController extends Controller
{
    public function __construct(
        private ReferralService $referralService,
    ) {}

    // GET /api/v1/referrals
    public function index(Request $request): JsonResponse
    {
        $stats = $this->referralService->getStats($request->user());

        return response()->json([
            'success' => true,
            'data'    => $stats,
        ]);
    }

    // POST /api/v1/referrals/apply
    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate([
            'referral_code' => ['required', 'string'],
        ]);

        $referral = $this->referralService->applyReferralCode(
            $request->user(),
            $data['referral_code']
        );

        return response()->json([
            'success' => true,
            'message' => 'Referral code applied. Reward will be credited after your first transaction.',
            'data'    => $referral,
        ]);
    }

    // POST /api/v1/referrals/regenerate-code
    public function regenerateCode(Request $request): JsonResponse
    {
        $newCode = $this->referralService->regenerateCode($request->user());

        return response()->json([
            'success' => true,
            'message' => 'New referral code generated.',
            'data'    => [
                'referral_code' => $newCode,
                'referral_link' => config('app.url') . '/register?ref=' . $newCode,
            ],
        ]);
    }
}