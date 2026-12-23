<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TopUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Credit top-up endpoints for both credit wallets (reveal + AI-gen).
 *
 * Stripe-ready: purchase() returns an optional stripe_checkout_url for future
 * checkout integration, while today it applies the top-up directly.
 */
class TopupController extends Controller
{
    public function __construct(private TopUpService $service)
    {
    }

    /**
     * GET /api/topup-packages
     * List purchasable top-up packages. Optional ?wallet=reveal|ai_gen.
     */
    public function packages(Request $request): JsonResponse
    {
        $wallet = $request->query('wallet');

        return response()->json([
            'packages' => $this->service->packages(is_string($wallet) ? $wallet : null),
        ]);
    }

    /**
     * POST /api/topup/purchase
     * Purchase a top-up package + add credits to the selected wallet.
     *
     * Body: { package_id: int }
     */
    public function purchase(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'package_id' => ['required', 'integer'],
        ]);

        try {
            $result = $this->service->purchase($user->id, (int) $validated['package_id']);
        } catch (\InvalidArgumentException $e) {
            // Misconfigured package (unknown wallet) - a server-side data error
            // (F3). Log it, but answer 422 instead of leaking a 500.
            report($e);

            return response()->json([
                'message' => 'This top-up package is not available.',
            ], 422);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            // Stripe API/network failure: clear 502, no stack trace, no secrets.
            Log::error('Stripe top-up checkout failed', [
                'error' => get_class($e),
                'http_status' => $e->getHttpStatus(),
                'stripe_code' => $e->getStripeCode(),
            ]);

            return response()->json([
                'message' => 'Payment provider error. Please try again later.',
            ], 502);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'topup' => $result,
        ], 201);
    }
}
