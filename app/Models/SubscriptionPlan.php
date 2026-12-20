<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'slug',
        'code',
        'name',
        'reveal_monthly_credits',
        'monthly_search_limit',
        'daily_search_limit',
        'ai_gen_limit',
        'max_results_per_query',
        'price',
        'annual_price',
        'currency',
        'stripe_product_id',
        'stripe_monthly_price_id',
        'stripe_annual_price_id',
        'is_active',
        'payment_gateway_required',
    ];

    protected $casts = [
        'reveal_monthly_credits' => 'integer',
        'monthly_search_limit' => 'integer',
        'daily_search_limit' => 'integer',
        'ai_gen_limit' => 'integer',
        'max_results_per_query' => 'integer',
        'price' => 'decimal:2',
        'annual_price' => 'decimal:2',
        'is_active' => 'boolean',
        'payment_gateway_required' => 'boolean',
    ];

    /**
     * Get all users assigned to this plan.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'subscription_plan_id');
    }
}
