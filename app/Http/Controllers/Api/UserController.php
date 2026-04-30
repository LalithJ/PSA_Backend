<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\SubscriptionPlan;

class UserController extends Controller
{
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        // We validate against the User table now since names moved there in your Model
        $data = $request->validate([
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => 'sometimes|nullable|string|max:20',
            'location' => 'sometimes|nullable|string|max:255',
            'bio' => 'sometimes|nullable|string',
            'avatar_url' => 'sometimes|nullable|url',
        ]);

        // 1. Update User Table (Names and Email)
        $user->update(array_intersect_key($data, array_flip(['first_name', 'last_name', 'email'])));

        // 2. Update Profile Table (Bio, Location, etc.)
        // We use updateOrCreate just in case the profile row doesn't exist yet
        $user->profile()->updateOrCreate(
            ['user_id' => $user->id],
            array_intersect_key($data, array_flip(['phone', 'location', 'bio', 'avatar_url']))
        );

        // Load both relationships so React gets the full picture
        return response()->json([
            'data' => $user->load(['profile', 'plan'])
        ]);
    }

    public function updateSubscription(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan' => 'required|in:free,starter,business',
        ]);

        // Find the actual Plan ID from your subscription_plans table
        $planRecord = SubscriptionPlan::where('slug', $data['plan'])->firstOrFail();

        $user = $request->user();

        // Update the User table with the new ID and expiry
        $user->update([
            'subscription_plan_id' => $planRecord->id,
            'subscription_expires_at' => now()->addMonth(),
            // Optional: You might want to reset monthly_credits here 
            // based on $planRecord->monthly_credits
            'monthly_credits' => $planRecord->monthly_credits,
        ]);

        return response()->json([
            'message' => 'Subscription updated successfully',
            'data' => $user->load(['profile', 'plan'])
        ]);
    }
}
