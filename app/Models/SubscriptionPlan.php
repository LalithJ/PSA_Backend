<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'monthly_credits',
        'search_limit',
        'price',
        'stripe_product_id',
        'is_active',
    ];

    protected $casts = [
        'monthly_credits' => 'integer',
        'search_limit' => 'integer',
        'price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * Get all users assigned to this plan.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'subscription_plan_id');
    }
}
