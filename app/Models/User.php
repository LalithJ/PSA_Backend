<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'monthly_credits',
        'topup_credits',
        'subscription_plan_id',
        'subscription_expires_at',
        'last_credit_reset_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'subscription_expires_at' => 'datetime',
        'last_credit_reset_at' => 'datetime',
    ];
    protected $appends = [
        'remaining_searches',
    ];

    /**
     * Get the user's current subscription plan.
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class, 'user_id');
    }

    public function searchHistory(): HasMany
    {
        return $this->hasMany(SearchHistory::class, 'user_id');
    }

    public function exportRequests(): HasMany
    {
        return $this->hasMany(ExportRequest::class, 'user_id');
    }

    public function myContacts(): HasMany
    {
        return $this->hasMany(MyContact::class, 'user_id');
    }

    /**
     * Get the contacts specifically revealed by this user.
     * This is a filtered version of myContacts for easy access.
     */
    public function revealedContacts(): HasMany
    {
        return $this->hasMany(MyContact::class, 'user_id')->where('is_revealed', true);
    }

    /**
     * Relationship for credit tracking/ledger.
     */
    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class, 'user_id');
    }
    public function getRemainingSearchesAttribute(): int
    {
        $limit = $this->plan->search_limit ?? 0;

        // This uses the index we just created
        $used = $this->searchHistory()
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        return max(0, $limit - $used);
    }
}
