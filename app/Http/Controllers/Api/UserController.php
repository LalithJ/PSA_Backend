<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
            'current_password' => 'sometimes|nullable|string',
            'phone' => 'sometimes|nullable|string|max:20',
            'location' => 'sometimes|nullable|string|max:255',
            'bio' => 'sometimes|nullable|string',
            'avatar_url' => 'sometimes|nullable|url:http,https',
        ]);

        // Changing the sign-in email is a sensitive action: it requires the
        // current password, and the target must not be an ADMIN_EMAILS address
        // (a user must not be able to claim admin by renaming their account).
        if (array_key_exists('email', $data)) {
            $newEmail = strtolower(trim((string) $data['email']));
            $currentEmail = strtolower((string) $user->email);

            if ($newEmail !== $currentEmail) {
                $currentPassword = (string) $request->input('current_password', '');

                if ($currentPassword === '' || ! Hash::check($currentPassword, (string) $user->password)) {
                    throw ValidationException::withMessages([
                        'current_password' => ['The current password is incorrect.'],
                    ]);
                }

                $admins = array_map('strtolower', array_filter(array_map('trim', (array) config('auth.admin_emails', []))));

                if (in_array($newEmail, $admins, true)) {
                    throw ValidationException::withMessages([
                        'email' => ['That email address cannot be used.'],
                    ]);
                }
            }
        }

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

    /**
     * GET /api/plans
     * List active subscription plans (DB-driven, Stripe-ready shape).
     */
    public function plans(): JsonResponse
    {
        $plans = SubscriptionPlan::where('is_active', true)
            ->orderBy('price')
            ->get()
            ->map(fn (SubscriptionPlan $p) => [
                'id' => $p->id,
                'slug' => $p->slug,
                'code' => $p->code,
                'name' => $p->name,
                'reveal_monthly_credits' => $p->reveal_monthly_credits,
                'monthly_search_limit' => $p->monthly_search_limit,
                'daily_search_limit' => $p->daily_search_limit,
                'ai_gen_limit' => $p->ai_gen_limit,
                'max_results_per_query' => $p->max_results_per_query,
                'price_monthly' => (float) $p->price,
                'price_annual' => (float) $p->annual_price,
                'currency' => $p->currency,
                'stripe_product_id' => $p->stripe_product_id,
                'stripe_monthly_price_id' => $p->stripe_monthly_price_id,
                'stripe_annual_price_id' => $p->stripe_annual_price_id,
            ]);

        return response()->json(['plans' => $plans]);
    }

    public function updateSubscription(Request $request): JsonResponse
    {
        // DECISION (2026-12): main plans/subscriptions are sold ONLY through
        // JVZoo (JVZIPN). There is no in-app plan change any more - not for a
        // normal user and not for an admin - and Stripe is never called.
        // Stripe is used for top-up packages only. See docs/DECISIONS.md.
        return response()->json([
            'message' => 'Plan changes are handled through JVZoo',
            'code' => 'plan_changes_via_jvzoo',
        ], 403);
    }
}
