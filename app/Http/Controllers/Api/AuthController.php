<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email|unique:users,email',
            'password' => 'required|min:8|confirmed',
            'first_name' => 'required|string',
            'last_name' => 'required|string'
        ]);

        // 1. Ensure free plan exists
        $freePlan = SubscriptionPlan::where('slug', 'free')->first();

if (!$freePlan) {
    return response()->json([
        'message' => 'Free plan is not configured'
    ], 500);
}

        // 2. Create user
        $user = User::create([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'subscription_plan_id' => $freePlan->id,
            'monthly_credits' => $freePlan->monthly_credits,
            'topup_credits' => 0,
        ]);

        // 3. Create profile ONCE (deterministic)
        $user->profile()->create([
            'last_login_at' => now(),
        ]);

        $token = $user->createToken('people-search-app')->plainTextToken;

        return response()->json([
            'user' => $user->load(['profile', 'plan']),
            'token' => $token
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required'
        ]);

        $user = User::where('email', $request->email)->firstOrFail();

        if (!Hash::check($request->password, $user->password)) {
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
        return response()->json(
            $request->user()->load(['profile', 'plan'])
        );
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully'
        ]);
    }
}