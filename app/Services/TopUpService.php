<?php

namespace App\Services;

use App\Models\CreditTransaction;
use App\Models\TopupPackage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Cashier;
use RuntimeException;

/**
 * Handles credit top-ups for BOTH credit wallets (reveal + AI-gen).
 *
 * STRIPE COMPATIBILITY:
 * The authoritative entry point is `purchase()`. It calls `createPayment()`,
 * which TODAY completes the credit add immediately (a direct-add fallback so
 * the Credits page is usable without a payment gateway). Its return shape
 * includes `stripe_checkout_url` (null for now) so that swapping in real
 * Stripe means implementing Stripe Checkout inside `createPayment()` and
 * returning the hosted checkout URL — no caller changes required.
 *
 * When Stripe is wired:
 *   - createPayment() -> Stripe\\Checkout\\Session::create(...), return ['url' => ...];
 *   - the Stripe webhook (or success redirect) confirms payment and then calls
 *     `applyTopUp()` to credit the wallet + write the ledger row.
 *
 * Concurrency: credit addition uses DB::transaction + lockForUpdate on the
 * user row, matching the existing CreditService / AiGenCreditService behaviour.
 */
class TopUpService
{
    /** Backwards-compatible alias so callers can keep using an old name if needed. */
    public const TOPUP_TYPES = ['reveal_topup_credit', 'ai_gen_topup_credit'];

    public function __construct(private ?object $stripe = null)
    {
        // Stripe client is resolved lazily on first payment use (M4): building
        // it eagerly in the constructor breaks non-payment routes when Cashier
        // is not configured. Tests inject a fake duck-typed client.
    }

    private function stripe(): object
    {
        return $this->stripe ??= Cashier::stripe();
    }

    /**
     * Purchase a top-up package (Stripe-ready entry point).
     *
     * @param  int  $userId
     * @param  int  $packageId
     * @return array{ wallet: string, credits_added: int, reveal_monthly_credits: int,
     *                reveal_topup_credits: int, ai_gen_monthly_credits: int,
     *                ai_gen_topup_credits: int, stripe_checkout_url: ?string }
     *
     * @throws RuntimeException When the package is invalid/inactive.
     */
    public function purchase(int $userId, int $packageId): array
    {
        $package = TopupPackage::where('id', $packageId)->where('is_active', true)->first();

        if (!$package) {
            throw new RuntimeException('Top-up package not found.');
        }

        // A package that requires a real payment gateway must not credit directly.
        // Create a Stripe Checkout session; credits are applied only after the
        // webhook confirms payment (applyTopUp on checkout.session.completed).
        if ($package->payment_gateway_required) {
            $payment = $this->createPayment($package, $userId);

            return [
                'wallet' => $package->wallet,
                'credits_added' => $package->credits,
                'reveal_monthly_credits' => 0,
                'reveal_topup_credits' => 0,
                'ai_gen_monthly_credits' => 0,
                'ai_gen_topup_credits' => 0,
                'applied' => false,
                'payment_required' => true,
                'payment_configured' => !empty($payment['url']),
                'stripe_checkout_url' => $payment['url'],
                'message' => empty($payment['url'])
                    ? 'Payment is not configured for this package.'
                    : null,
            ];
        }

        // Non-gateway path: direct-add. Refused by default: a package that does
        // not require a payment gateway must not hand out credits for free.
        // Only an admin (ADMIN_EMAILS) or an explicit config flag may do it.
        $user = User::find($userId);
        $allowed = ($user && $user->isAdmin()) || (bool) config('topup.allow_direct_add', false);

        if (! $allowed) {
            throw new RuntimeException('Direct top-up purchases are disabled.');
        }

        $this->applyTopUp($userId, $package);

        return $this->buildResponse($userId, $package, null, true);
    }

    /**
     * Create a Stripe Checkout Session for a top-up package.
     *
     * Returns the hosted checkout URL. When the session is completed, the
     * Stripe webhook (`checkout.session.completed`) reads the metadata and
     * calls `applyTopUp()` to credit the package's wallet.
     *
     * @return array{ url: ?string, session_id: ?string }
     */
    private function createPayment(TopupPackage $package, int $userId): array
    {
        $priceId = $package->stripe_price_id;

        if (empty($priceId)) {
            return ['url' => null, 'session_id' => null];
        }

        $base = rtrim((string) config('stripe.base_url'), '/');
        $successPath = config('stripe.success_url', '/credits');
        $cancelPath = config('stripe.cancel_url', '/credits');
        $successUrl = config('stripe.success_url_absolute') ?: $base . '/' . ltrim($successPath, '/');
        $cancelUrl = config('stripe.cancel_url_absolute') ?: $base . '/' . ltrim($cancelPath, '/');

        $session = $this->stripe()->checkout->sessions->create([
            'mode' => 'payment',
            'line_items' => [[
                'price' => $priceId,
                'quantity' => 1,
            ]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => [
                'user_id' => (string) $userId,
                'package_id' => (string) $package->id,
            ],
        ]);

        return ['url' => $session->url, 'session_id' => $session->id];
    }

    /**
     * Apply a confirmed top-up: credit the correct wallet + write the ledger row.
     * Concurrency-safe (locks the user row). Used directly by the non-payment
     * fallback and will be called from the Stripe webhook.
     */
    public function applyTopUp(int $userId, TopupPackage $package, ?string $referenceId = null): bool
    {
        return DB::transaction(function () use ($userId, $package, $referenceId) {
            $user = User::where('id', $userId)->lockForUpdate()->first();

            if (!$user) {
                throw new RuntimeException('User not found.');
            }

            // Idempotency for a caller-supplied reference (the Stripe session id):
            // if this user's ledger already has that reference, do not credit
            // again. Runs under the user row lock, so two concurrent deliveries
            // for the same session serialise and only one credits.
            // Only when a reference is passed: direct purchases pass null and
            // fall back to reference_id = package id (shared across users), so
            // checking that would wrongly block repeat purchases.
            if ($referenceId !== null && $referenceId !== '') {
                $alreadyCredited = CreditTransaction::where('user_id', $user->id)
                    ->where('reference_id', $referenceId)
                    ->exists();

                if ($alreadyCredited) {
                    return false;
                }
            }

            $amount = $package->credits;

            // Fail loudly on an unknown wallet instead of silently crediting reveal (N9).
            match ($package->wallet) {
                'ai_gen' => $user->increment('ai_gen_topup_credits', $amount),
                'reveal' => $user->increment('reveal_topup_credits', $amount),
                default => throw new \InvalidArgumentException("Unknown top-up wallet: {$package->wallet}"),
            };

            CreditTransaction::create([
                'user_id' => $user->id,
                'amount' => $amount,
                'type' => $package->transactionType(),
                'description' => "Top-up: {$package->name}",
                // Default unchanged (package id); the Stripe webhook passes the
                // session id so a replay can check the ledger for double-credit.
                'reference_id' => $referenceId ?? (string) $package->id,
            ]);

            return true;
        });
    }

    /**
     * Refresh the user's balances and shape the response.
     */
    private function buildResponse(int $userId, TopupPackage $package, ?string $stripeUrl, bool $applied): array
    {
        $user = User::find($userId);

        return [
            'wallet' => $package->wallet,
            'credits_added' => $package->credits,
            'reveal_monthly_credits' => $user?->reveal_monthly_credits ?? 0,
            'reveal_topup_credits' => $user?->reveal_topup_credits ?? 0,
            'ai_gen_monthly_credits' => $user?->ai_gen_monthly_credits ?? 0,
            'ai_gen_topup_credits' => $user?->ai_gen_topup_credits ?? 0,
            'applied' => $applied,
            'payment_required' => false,
            'stripe_checkout_url' => $stripeUrl,
        ];
    }

    /**
     * List active top-up packages, optionally filtered by wallet.
     *
     * @param  string|null  $wallet  'reveal' | 'ai_gen' | null (all)
     */
    public function packages(?string $wallet = null): array
    {
        $query = TopupPackage::where('is_active', true)
            // Deterministic: reveal wallet first, then ai_gen; then by price.
            // CASE expression works on both MySQL and SQLite (tests run on sqlite).
            ->orderByRaw("CASE wallet WHEN 'reveal' THEN 0 ELSE 1 END")
            ->orderBy('price');

        if ($wallet !== null && in_array($wallet, ['reveal', 'ai_gen'], true)) {
            $query->where('wallet', $wallet);
        }

        return $query->get(['id', 'name', 'credits', 'wallet', 'price', 'stripe_price_id', 'payment_gateway_required'])->toArray();
    }
}
