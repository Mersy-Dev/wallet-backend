<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Wallet;
use App\Models\AuditLog;
use App\Services\ReferralService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class AuthController extends Controller
{
    // CORRECT — inject WalletService
public function __construct(
    private ReferralService $referralService,
    private WalletService $walletService,      // ADD THIS
) {}

    // -----------------------------------------------
    // REGISTER
    // POST /api/v1/auth/register
    // -----------------------------------------------

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'          => ['required', 'string', 'max:100'],
            'email'         => ['required', 'email', 'unique:users,email'],
            'phone'         => ['required', 'string', 'max:20', 'unique:users,phone'],
            'password'      => ['required', 'string', 'min:8', 'confirmed'],
            'referral_code' => ['nullable', 'string'],
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name'          => $data['name'],
                'email'         => $data['email'],
                'phone'         => $data['phone'],
                'password'      => Hash::make($data['password']),
                'kyc_status'    => 'unverified',
                'kyc_tier'      => 1,
                'referral_code' => strtoupper(Str::random(8)),
            ]);

            // Auto-create wallet
            Wallet::create([
                'user_id'       => $user->id,
                'balance'       => 0.00,
                'ledger_balance' => 0.00,
                'currency'      => 'NGN',
                'daily_limit'   => 50000.00,
                'is_frozen'     => false,
            ]);

            return $user;
        });

        // Apply referral code if provided
        if (!empty($data['referral_code'])) {
            try {
                $this->referralService->applyReferralCode($user, $data['referral_code']);
            } catch (\Exception $e) {
                // Non-fatal — log but don't fail registration
                \Log::info('Referral apply failed: ' . $e->getMessage());
            }
        }

        AuditLog::record('auth.registered', $user->id, 'New user registered', $request);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Registration successful.',
            'data'    => [
                'user'  => $this->formatUser($user),
                'token' => $token,
            ],
        ], 201);
    }

    // -----------------------------------------------
    // LOGIN
    // POST /api/v1/auth/login
    // -----------------------------------------------

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
            'otp'      => ['nullable', 'string', 'digits:6'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (!$user || !Hash::check($data['password'], $user->password)) {
            AuditLog::record('auth.login_failed', null, 'Invalid credentials for: ' . $data['email'], $request);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        // 2FA check
        if ($user->two_factor_enabled) {
            if (empty($data['otp'])) {
                return response()->json([
                    'success'      => false,
                    'message'      => 'Two-factor authentication required.',
                    'requires_2fa' => true,
                ], 200);
            }

            $google2fa = new Google2FA();
            $valid     = $google2fa->verifyKey($user->two_factor_secret, $data['otp']);

            if (!$valid) {
                AuditLog::record('auth.2fa_failed', $user->id, '2FA verification failed', $request);

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid OTP. Please try again.',
                ], 422);
            }
        }

        // Revoke old tokens and issue new one
        $user->tokens()->delete();
        $token = $user->createToken('auth_token')->plainTextToken;

        AuditLog::record('auth.login', $user->id, 'User logged in', $request);

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data'    => [
                'user'  => $this->formatUser($user),
                'token' => $token,
            ],
        ]);
    }

    // -----------------------------------------------
    // LOGOUT
    // POST /api/v1/auth/logout
    // -----------------------------------------------

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        AuditLog::record('auth.logout', $request->user()->id, 'User logged out', $request);

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }

    // -----------------------------------------------
    // ME
    // GET /api/v1/auth/me
    // -----------------------------------------------

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('wallet');

        return response()->json([
            'success' => true,
            'data'    => [
                'user'   => $this->formatUser($user),
                'wallet' => $user->wallet ? [
                    'balance'        => $user->wallet->balance,
                    'ledger_balance' => $user->wallet->ledger_balance,
                    'currency'       => $user->wallet->currency,
                    'is_frozen'      => $user->wallet->is_frozen,
                    'daily_limit'    => $user->wallet->daily_limit,
                ] : null,
            ],
        ]);
    }

    // -----------------------------------------------
    // ENABLE 2FA — STEP 1: Generate secret + QR
    // POST /api/v1/auth/2fa/enable
    // -----------------------------------------------

    public function enable2FA(Request $request): JsonResponse
    {
        $user     = $request->user();
        $google2fa = new Google2FA();

        $secret = $google2fa->generateSecretKey();

        // Store secret temporarily (not enabled yet until verified)
        $user->update(['two_factor_secret' => $secret]);

        $qrCodeUrl = $google2fa->getQRCodeUrl(
            config('app.name'),
            $user->email,
            $secret
        );

        return response()->json([
            'success' => true,
            'message' => 'Scan the QR code with your authenticator app, then verify with an OTP.',
            'data'    => [
                'secret'     => $secret,
                'qr_code_url' => $qrCodeUrl,
            ],
        ]);
    }

    // -----------------------------------------------
    // VERIFY 2FA — STEP 2: Confirm and activate
    // POST /api/v1/auth/2fa/verify
    // -----------------------------------------------

    public function verify2FA(Request $request): JsonResponse
    {
        $data = $request->validate([
            'otp' => ['required', 'digits:6'],
        ]);

        $user     = $request->user();
        $google2fa = new Google2FA();

        if (!$user->two_factor_secret) {
            return response()->json([
                'success' => false,
                'message' => 'Please initiate 2FA setup first.',
            ], 400);
        }

        $valid = $google2fa->verifyKey($user->two_factor_secret, $data['otp']);

        if (!$valid) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid OTP. Please try again.',
            ], 422);
        }

        $user->update(['two_factor_enabled' => true]);

        AuditLog::record('auth.2fa_enabled', $user->id, '2FA enabled', $request);

        return response()->json([
            'success' => true,
            'message' => 'Two-factor authentication has been enabled.',
        ]);
    }

    // -----------------------------------------------
    // DISABLE 2FA
    // POST /api/v1/auth/2fa/disable
    // -----------------------------------------------

    public function disable2FA(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (!Hash::check($data['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Incorrect password.',
            ], 422);
        }

        $user->update([
            'two_factor_enabled' => false,
            'two_factor_secret'  => null,
        ]);

        AuditLog::record('auth.2fa_disabled', $user->id, '2FA disabled', $request);

        return response()->json([
            'success' => true,
            'message' => 'Two-factor authentication has been disabled.',
        ]);
    }

    // -----------------------------------------------
    // FORMAT USER HELPER
    // -----------------------------------------------

    private function formatUser(User $user): array
    {
        return [
            'id'                  => $user->id,
            'name'                => $user->name,
            'email'               => $user->email,
            'phone'               => $user->phone,
            'kyc_status'          => $user->kyc_status,
            'kyc_tier'            => $user->kyc_tier,
            'two_factor_enabled'  => $user->two_factor_enabled,
            'referral_code'       => $user->referral_code,
            'email_verified_at'   => $user->email_verified_at,
            'created_at'          => $user->created_at,
        ];
    }
}