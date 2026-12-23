<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Cashier\Billable;

class User extends Authenticatable
{
    use HasApiTokens, Billable;

    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'reveal_monthly_credits',
        'reveal_topup_credits',
        'ai_gen_monthly_credits',
        'ai_gen_topup_credits',
        'subscription_plan_id',
        'subscription_expires_at',
        'suspended_at',
        'suspended_reason',
        'subscription_source',
        'subscription_product_id',
        'subscription_price_paid',
        'subscription_currency',
        'jvzoo_bill_event_key',
        'last_credit_reset_at',
        'ai_gen_last_reset_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // Raw JVZoo amount — the API exposes the configured product price instead.
        'subscription_price_paid',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'subscription_expires_at' => 'datetime',
        'suspended_at' => 'datetime',
        'subscription_price_paid' => 'decimal:2',
        'last_credit_reset_at' => 'datetime',
        'ai_gen_last_reset_at' => 'datetime',
    ];
    protected $appends = [
        'remaining_searches',
        'remaining_daily_searches',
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

    /**
     * Reveal credit system transactions (reveal_monthly_credit, reveal_topup_credit, reveal_credit_deduction, reveal_credit_refund).
     */
    public function revealCreditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class, 'user_id')
            ->whereIn('type', ['reveal_monthly_credit', 'reveal_topup_credit', 'reveal_credit_deduction', 'reveal_credit_refund']);
    }

    /**
     * AI generation credit system transactions (ai_gen_monthly_credit, ai_gen_topup_credit, ai_gen_credit_deduction, ai_gen_credit_refund).
     */
    /**
     * True when this account is listed in ADMIN_EMAILS (no role column exists).
     */
    public function isAdmin(): bool
    {
        $admins = array_map('strtolower', (array) config('auth.admin_emails', []));

        return in_array(strtolower((string) $this->email), $admins, true);
    }

    public function aiGenCreditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class, 'user_id')
            ->whereIn('type', ['ai_gen_monthly_credit', 'ai_gen_topup_credit', 'ai_gen_credit_deduction', 'ai_gen_credit_refund']);
    }
    public function getRemainingSearchesAttribute(): int
    {
        $limit = $this->plan->monthly_search_limit ?? 0;

        // This uses the index we just created
        $used = $this->searchHistory()
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        return max(0, $limit - $used);
    }

    /**
     * Remaining daily searches for the current UTC calendar day.
     * Mirrors the existing monthly mechanism (SearchHistory count since the
     * period start), extended to the UTC day boundary. This is a server-side
     * anti-abuse cap, NOT a credit balance.
     */
    public function getRemainingDailySearchesAttribute(): int
    {
        $limit = $this->plan->daily_search_limit ?? 0;

        $used = $this->searchHistory()
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        return max(0, $limit - $used);
    }
}
