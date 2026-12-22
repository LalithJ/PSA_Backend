<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A purchasable top-up package for one of the two credit wallets.
 *
 * Determination: `wallet` selects which wallet the credits are added to:
 *   - 'reveal' -> users.reveal_topup_credits  (CreditTransaction.type: 'reveal_topup_credit')
 *   - 'ai_gen' -> users.ai_gen_topup_credits   (CreditTransaction.type: 'ai_gen_topup_credit')
 *
 * `stripe_price_id` is reserved for future Stripe checkout integration.
 */
class TopupPackage extends Model
{
    protected $fillable = [
        'name',
        'credits',
        'wallet',
        'price',
        'stripe_price_id',
        'payment_gateway_required',
        'is_active',
    ];

    protected $casts = [
        'credits' => 'integer',
        'price' => 'decimal:2',
        'payment_gateway_required' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * The credit transaction type recorded when this package is purchased.
     */
    public function transactionType(): string
    {
        return match ($this->wallet) {
            'ai_gen' => 'ai_gen_topup_credit',
            'reveal' => 'reveal_topup_credit',
            default => throw new \InvalidArgumentException("Unknown top-up wallet: {$this->wallet}"),
        };
    }
}
