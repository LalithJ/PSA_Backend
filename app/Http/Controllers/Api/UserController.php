<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $user->profile;

        $data = $request->validate([
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'email', Rule::unique('user_profiles', 'email')->ignore($profile->id)],
            'phone' => 'sometimes|nullable|string|max:20',
            'location' => 'sometimes|nullable|string|max:255',
            'bio' => 'sometimes|nullable|string',
            'avatar_url' => 'sometimes|nullable|url',
        ]);

        // Update user profile
        $profile->update($data);

        // Update main user email if provided
        if (isset($data['email'])) {
            $user->update(['email' => $data['email']]);
        }

        return response()->json(
            $user->load('profile')
        );
    }

    public function updateSubscription(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan' => 'required|in:free,basic,premium,enterprise'
        ]);

        $profile = $request->user()->profile;
        $profile->update([
            'subscription_plan' => $data['plan'],
            'subscription_expires_at' => now()->addMonth(), // Example: 1 month subscription
        ]);

        return response()->json([
            'message' => 'Subscription updated successfully',
            'user' => $request->user()->load('profile')
        ]);
    }
}