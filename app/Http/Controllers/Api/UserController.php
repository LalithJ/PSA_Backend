<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\SubscriptionPlan;
use App\Services\SubscriptionService;

class UserController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions)
    {
    }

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
            'avatar_url' => 'sometimes|nullable|url:http,https',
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
        $data = $request->validate([
            // Validate against the DB catalog instead of a hardcoded slug list.
            'plan' => ['required', 'string', Rule::exists('subscription_plans', 'slug')->where('is_active', true)],
            'billing' => 'sometimes|in:monthly,annual',
        ]);

        // Find the actual Plan ID from your subscription_plans table
        $planRecord = SubscriptionPlan::where('slug', $data['plan'])->firstOrFail();

        $user = $request->user();

        // Plan changes come from the JVZoo IPN. Without a payment flag every
        // plan applied instantly, i.e. any user could switch to Enterprise for
        // free — only ADMIN_EMAILS may still use this endpoint.
        if (! $user->isAdmin()) {
            return response()->json([
                'message' => 'Plan changes are handled at checkout.',
                'code' => 'plan_change_not_allowed',
            ], 403);
        }

        $billing = $data['billing'] ?? 'monthly';

        $result = $this->subscriptions->subscribe($user, $planRecord, $billing);

        // A plan that requires a real payment gateway is NOT applied yet — the
        // user keeps their current plan until payment is confirmed. Preserve the
        // existing 200 / { message, data: current-user } contract.
        if ($result['payment_required']) {
            return response()->json([
                'message' => $result['message'] ?? 'This plan requires a payment gateway and was not applied.',
                'payment_required' => true,
                'payment_configured' => $result['payment_configured'] ?? false,
                'stripe_checkout_url' => $result['stripe_checkout_url'],
                'data' => $user->load(['profile', 'plan']),
            ]);
        }

        return response()->json([
            'message' => 'Subscription updated successfully',
            'payment_required' => false,
            'data' => $result['user'],
        ]);
    }
}
