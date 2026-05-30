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

    // -----------------------------------------------
    // GET REFERRAL STATS + HISTORY
    // GET /api/v1/referrals
    // -----------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $stats = $this->referralService->getStats($request->user());

        return response()->json([
            'success' => true,
            'data'    => $stats,
        ]);
    }

    // -----------------------------------------------
    // GET REFERRAL STATS (alias)
    // GET /api/v1/referrals/stats
    // -----------------------------------------------

    public function stats(Request $request): JsonResponse
    {
        $stats = $this->referralService->getStats($request->user());

        return response()->json([
            'success' => true,
            'data'    => [
                'referral_code'       => $stats['referral_code'],
                'referral_link'       => $stats['referral_link'],
                'total_referrals'     => $stats['total_referrals'],
                'credited'            => $stats['credited'],
                'pending'             => $stats['pending'],
                'total_earned'        => $stats['total_earned'],
                'reward_per_referral' => $stats['reward_per_referral'],
                'formatted_earned'    => '₦' . number_format($stats['total_earned'], 2),
            ],
        ]);
    }

    // -----------------------------------------------
    // APPLY REFERRAL CODE (after registration)
    // POST /api/v1/referrals/apply
    // -----------------------------------------------

    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate([
            'referral_code' => ['required', 'string', 'size:8'],
        ]);

        $referral = $this->referralService->applyReferralCode(
            newUser: $request->user(),
            referralCode: strtoupper($data['referral_code'])
        );

        return response()->json([
            'success' => true,
            'message' => 'Referral code applied successfully. Your referrer will be rewarded after your first transaction.',
            'data'    => [
                'reward_amount' => $referral->reward_amount,
            ],
        ]);
    }

    // -----------------------------------------------
    // REGENERATE REFERRAL CODE
    // POST /api/v1/referrals/regenerate
    // -----------------------------------------------

    public function regenerate(Request $request): JsonResponse
    {
        $newCode = $this->referralService->regenerateCode($request->user());

        return response()->json([
            'success' => true,
            'message' => 'Your referral code has been updated.',
            'data'    => [
                'referral_code' => $newCode,
                'referral_link' => config('app.url') . '/register?ref=' . $newCode,
            ],
        ]);
    }
}