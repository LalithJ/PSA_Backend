<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        // Accounts are onboarded through the JVZoo IPN. Public self-registration
        // is closed unless REGISTRATION_ENABLED=true (local/dev only).
        if (! config('auth.registration_enabled', false)) {
            return response()->json([
                'message' => 'Registration is closed. Accounts are created through the purchase flow.',
                'code' => 'registration_closed',
            ], 403);
        }

        $data = $request->validate([
            'email' => 'required|email|unique:users,email',
            'password' => 'required|min:8|confirmed',
            'first_name' => 'required|string',
            'last_name' => 'required|string'
        ]);

        // New accounts default to the lowest active paid tier (Starter).
        // The legacy 'free' plan was removed (2026_08_10_000006 reset the catalog
        // to Starter / Pro / Enterprise only), so there is no dependency on it here.
        $starter = SubscriptionPlan::where('slug', 'starter')->first();

        if (!$starter) {
            return response()->json([
                'message' => 'Starter plan is not configured'
            ], 500);
        }

        // Assign the Starter plan to the new account. Initial account creation is
        // NOT a subscription purchase (plans are sold only through JVZoo; there is
        // no in-app plan checkout). A fresh account's default plan disposition is
        // intentional, so we assign directly.
        $user = DB::transaction(function () use ($data, $starter) {
            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'subscription_plan_id' => $starter->id,
                'reveal_monthly_credits' => $starter->reveal_monthly_credits,
                'reveal_topup_credits' => 0,
                'ai_gen_monthly_credits' => $starter->ai_gen_limit,
                'ai_gen_topup_credits' => 0,
            ]);

            // Create profile ONCE (deterministic), inside the same transaction.
            $user->profile()->create([
                'last_login_at' => now(),
            ]);

            return $user;
        });

        $token = $user->createToken('people-search-app')->plainTextToken;

        return response()->json([
            'user' => $user->load(['profile', 'plan']),
            'token' => $token
        ], 201);
    }

    /**
     * Set the password from the e-mailed link (new JVZoo buyers). Uses the
     * standard password broker token (password_reset_tokens table).
     */
    public function setPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $status = \Illuminate\Support\Facades\Password::broker()->reset(
            $data,
            function ($user, $password) {
                $user->forceFill(['password' => \Illuminate\Support\Facades\Hash::make($password)])->save();

                // U8: a password reset invalidates every existing Sanctum token.
                $user->tokens()->delete();
            }
        );

        if ($status === \Illuminate\Support\Facades\Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Password has been set. You can sign in.']);
        }

        return response()->json([
            'message' => 'This password link is invalid or has expired.',
            'code' => 'invalid_set_password_token',
        ], 422);
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required'
        ]);

        $user = User::where('email', $request->email)->first();

        // Uniform 422 for unknown email and wrong password (no user enumeration),
        // with a dummy hash check so both paths cost a bcrypt verification.
        $hash = $user?->password
            ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
        $passwordOk = Hash::check($request->password, $hash);

        if (!$user || !$passwordOk) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        // Update existing profile (must already exist)
        $user->profile()->updateOrCreate(
    ['user_id' => $user->id],
    ['last_login_at' => now()]
);

        $token = $user->createToken('people-search-app')->plainTextToken;

        return response()->json([
            'user' => $user->load(['profile', 'plan']),
            'token' => $token,
        ], 200);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user()->load(['profile', 'plan']);

        $product = $user->subscription_product_id
            ? config('jvzoo.products.' . $user->subscription_product_id)
            : null;

        return response()->json(array_merge($user->toArray(), [
            // Configured product price (not the raw ctransamount) until the
            // JVZoo amount format is settled.
            'subscription' => [
                'source' => $user->subscription_source,
                'product_id' => $user->subscription_product_id,
                'price' => is_array($product) ? ($product['price'] ?? null) : null,
                'currency' => $user->subscription_currency,
                'expires_at' => $user->subscription_expires_at?->toIso8601String(),
                'suspended_at' => $user->suspended_at?->toIso8601String(),
            ],
        ]));
    }

    /**
     * Re-send the set-password link. Identical response whether or not the
     * address exists (no account enumeration).
     */
    public function resendSetPassword(Request $request, \App\Services\Accounts\SetPasswordLink $links): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email']);
        $email = strtolower(trim((string) $data['email']));

        // Per-address throttle on top of the per-IP route throttle: one inbox
        // must not be flooded from many IPs. Enumeration-safe: the response is
        // identical whether or not the address has an account.
        $key = 'set-password-resend:' . hash('sha256', $email);

        if (RateLimiter::tooManyAttempts($key, 3)) {
            return response()->json([
                'message' => 'If that address has an account, a new link has been sent.',
            ]);
        }

        RateLimiter::hit($key, 600); // 3 per 10 minutes per address

        $user = \App\Models\User::whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user) {
            $links->send($user);
        }

        return response()->json([
            'message' => 'If that address has an account, a new link has been sent.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        // Cookie/session auth resolves a TransientToken, which has no delete().
        if ($token !== null && ! ($token instanceof \Laravel\Sanctum\TransientToken)) {
            $token->delete();
        }

        return response()->json([
            'message' => 'Logged out successfully'
        ]);
    }
}