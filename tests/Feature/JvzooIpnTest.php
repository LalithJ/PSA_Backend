<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class JvzooIpnTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    private const SECRET = 'test_jvzipn_secret';

    protected function refreshDatabase(): void
    {
        // no-op: schema created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'payment_unfulfilled_events', 'jvzoo_ipn_events', 'password_reset_tokens',
            'personal_access_tokens', 'user_profiles', 'search_history', 'users', 'subscription_plans',
        ] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('search_history', function ($t) {
            $t->string('id')->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('query')->nullable();
            $t->json('filters')->nullable();
            $t->integer('results_count')->default(0);
            $t->timestamps();
        });

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('monthly_search_limit')->default(0);
            $t->integer('daily_search_limit')->default(0);
            $t->integer('max_results_per_query')->default(30);
            $t->integer('ai_gen_limit')->default(0);
            $t->decimal('price', 8, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        foreach ([
            ['slug' => 'starter', 'name' => 'Starter', 'reveal_monthly_credits' => 300, 'monthly_search_limit' => 1000, 'ai_gen_limit' => 300],
            ['slug' => 'pro', 'name' => 'Pro', 'reveal_monthly_credits' => 1000, 'monthly_search_limit' => 10000, 'ai_gen_limit' => 1000],
            ['slug' => 'enterprise', 'name' => 'Enterprise', 'reveal_monthly_credits' => 5000, 'monthly_search_limit' => 50000, 'ai_gen_limit' => 1000],
        ] as $p) {
            SubscriptionPlan::create($p);
        }

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->foreignId('subscription_plan_id')->nullable();
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamp('subscription_expires_at')->nullable();
            $t->timestamp('suspended_at')->nullable();
            $t->string('suspended_reason', 16)->nullable();
            $t->string('subscription_source', 32)->nullable();
            $t->string('subscription_product_id', 64)->nullable();
            $t->string('jvzoo_bill_event_key', 64)->nullable();
            $t->decimal('subscription_price_paid', 10, 2)->nullable();
            $t->string('subscription_currency', 3)->nullable()->default('USD');
            $t->timestamps();
        });

        Schema::create('user_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('avatar_url')->nullable();
            $t->text('bio')->nullable();
            $t->string('phone')->nullable();
            $t->string('location')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('password_reset_tokens', function ($t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('jvzoo_ipn_events', function ($t) {
            $t->id();
            $t->string('event_key', 64)->unique();
            $t->string('receipt', 128)->nullable();
            $t->string('transaction_type', 32)->nullable();
            $t->string('product_id', 64)->nullable();
            $t->string('status', 16)->default('received');
            $t->text('error')->nullable();
            $t->json('payload');
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('payment_unfulfilled_events', function ($t) {
            $t->id();
            $t->string('provider', 32);
            $t->string('event_id', 255);
            $t->string('event_type', 64)->nullable();
            $t->string('event_kind', 32);
            $t->string('reference', 255)->nullable();
            $t->json('metadata')->nullable();
            $t->string('reason', 64);
            $t->string('status', 16)->default('pending');
            $t->timestamp('replayed_at')->nullable();
            $t->timestamps();
            $t->unique(['provider', 'event_id']);
        });

        config([
            'jvzoo.ipn_secret' => self::SECRET,
            'jvzoo.ops_email' => null,
            'jvzoo.products' => [
                '111' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => 30, 'grace_days' => 2],
                '222' => ['plan' => 'pro', 'initial_days' => 0, 'renewal_days' => 30, 'grace_days' => 0],
            ],
        ]);
    }

    private function signed(array $fields): array
    {
        $keys = array_values(array_filter(array_keys($fields), fn ($k) => $k !== 'cverify'));
        sort($keys);
        $pop = '';
        foreach ($keys as $k) {
            $pop .= $fields[$k] . '|';
        }
        $pop .= self::SECRET;
        $fields['cverify'] = strtoupper(substr(sha1($pop), 0, 8));

        return $fields;
    }

    private function payload(array $overrides = []): array
    {
        return $this->signed(array_merge([
            'ccustname' => 'Jane Buyer',
            'ccustemail' => 'jane@example.com',
            'cproditem' => '111',
            'cprodtype' => 'RECURRING',
            'ctransaction' => 'SALE',
            'ctransamount' => '3.00',
            'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700000000',
            'ctransvendor' => 'vendor',
            'cupsellreceipt' => '',
            'cvendthru' => '',
        ], $overrides));
    }

    private function postIpn(array $fields)
    {
        return $this->post('/api/jvzoo/ipn', $fields, ['Accept' => 'application/json']);
    }

    public function test_bad_signature_is_rejected_and_not_persisted(): void
    {
        $fields = $this->payload();
        $fields['cverify'] = 'DEADBEEF';

        $this->postIpn($fields)->assertStatus(403);

        $this->assertDatabaseCount('jvzoo_ipn_events', 0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_trial_sale_creates_the_account_with_a_seven_day_expiry(): void
    {
        $this->postIpn($this->payload())->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('starter', $user->plan->slug);
        $this->assertSame(300, $user->reveal_monthly_credits);
        $this->assertSame(300, $user->ai_gen_monthly_credits);
        $this->assertSame('jvzoo', $user->subscription_source);
        $this->assertSame('111', $user->subscription_product_id);
        $this->assertNull($user->suspended_at);
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
        $this->assertSame('Jane', $user->first_name);

        // Set-password token issued + payload persisted.
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'jane@example.com']);
        $this->assertDatabaseHas('jvzoo_ipn_events', ['status' => 'processed']);
    }

    public function test_non_trial_sale_uses_the_renewal_period(): void
    {
        $this->postIpn($this->payload(['cproditem' => '222', 'ccustemail' => 'pro@example.com', 'ctransreceipt' => 'RCPT-2']))->assertOk();

        $user = User::where('email', 'pro@example.com')->firstOrFail();
        $this->assertSame('pro', $user->plan->slug);
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));
    }

    public function test_duplicate_ipn_is_acknowledged_without_reprocessing(): void
    {
        $fields = $this->payload();

        $this->postIpn($fields)->assertOk();
        $this->postIpn($fields)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('jvzoo_ipn_events', 1);
    }

    public function test_unknown_product_is_recorded_alerted_and_acknowledged(): void
    {
        $this->postIpn($this->payload(['cproditem' => '999']))->assertOk();

        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'jvzoo',
            'reason' => 'unknown_product',
            'status' => 'pending',
        ]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_bill_extends_expiry_and_resets_monthly_credits(): void
    {
        $this->postIpn($this->payload())->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $user->update(['reveal_monthly_credits' => 0, 'ai_gen_monthly_credits' => 0]);
        $before = $user->subscription_expires_at->copy();

        $this->postIpn($this->payload([
            'ctransaction' => 'BILL',
            'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700000100',
        ]))->assertOk();

        $user->refresh();
        $this->assertSame(300, $user->reveal_monthly_credits);
        $this->assertSame(300, $user->ai_gen_monthly_credits);
        $this->assertTrue($user->subscription_expires_at->gt($before));
        // The trial expiry (now+7d) is still in the future, so the rebill adds 30 days to it.
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(37)->subMinute(), now()->addDays(37)->addMinute()));
    }

    public function test_refund_suspends_immediately_with_zero_grace(): void
    {
        $this->postIpn($this->payload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        // Refund while the trial is still active (grace_days = 2 for product 111).
        $this->postIpn($this->payload([
            'ctransaction' => 'RFND',
            'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700000200',
        ]))->assertOk();

        $user->refresh();
        $this->assertNotNull($user->suspended_at);

        $gate = app(SubscriptionGate::class);
        $this->assertTrue($gate->isExpired($user), 'A refund must block access immediately, ignoring grace days.');

        // A later SALE (reversed refund) clears the suspension.
        $this->postIpn($this->payload([
            'ctransaction' => 'SALE',
            'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700000300',
        ]))->assertOk();

        $user->refresh();
        $this->assertNull($user->suspended_at);
        $this->assertFalse($gate->isExpired($user));
    }

    public function test_cancel_rebill_keeps_access_until_expiry(): void
    {
        $this->postIpn($this->payload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $expiry = $user->subscription_expires_at->copy();

        $this->postIpn($this->payload([
            'ctransaction' => 'CANCEL-REBILL',
            'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700000400',
        ]))->assertOk();

        $user->refresh();
        $this->assertNull($user->suspended_at);
        $this->assertTrue($expiry->equalTo($user->subscription_expires_at));
        $this->assertFalse(app(SubscriptionGate::class)->isExpired($user));
    }

    public function test_refund_of_an_old_product_does_not_suspend_the_current_plan(): void
    {
        $this->postIpn($this->payload())->assertOk();
        // Upgrade to Pro (product 222), then the Starter product is refunded.
        $this->postIpn($this->payload([
            'ctransaction' => 'SALE',
            'cproditem' => '222',
            'ctransreceipt' => 'RCPT-3',
            'ctranstime' => '1700000500',
        ]))->assertOk();

        $this->postIpn($this->payload([
            'ctransaction' => 'RFND',
            'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700000600',
        ]))->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('pro', $user->plan->slug);
        $this->assertNull($user->suspended_at, 'A refund of the old Starter product must not suspend the Pro plan.');
    }

    public function test_returning_buyer_is_matched_by_the_cvendthru_user_id(): void
    {
        $user = User::create([
            'first_name' => 'Returning',
            'last_name' => 'Buyer',
            'email' => 'different@example.com',
            'password' => Hash::make('secret'),
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'starter')->value('id'),
        ]);

        // P7: cvendthru is trusted only when the buyer's email matches the
        // account's email (it is a purchase-link parameter a buyer can set).
        $this->postIpn($this->payload([
            'cvendthru' => (string) $user->id,
            'ccustemail' => 'different@example.com',
            'ctransaction' => 'SALE',
            'ctransreceipt' => 'RCPT-9',
            'ctranstime' => '1700000700',
        ]))->assertOk();

        $this->assertSame(1, User::count());
        $user->refresh();
        $this->assertNotNull($user->subscription_expires_at);
        $this->assertSame('jvzoo', $user->subscription_source);
    }

    public function test_cvendthru_with_a_different_buyer_email_is_not_trusted(): void
    {
        $user = User::create([
            'first_name' => 'Returning',
            'last_name' => 'Buyer',
            'email' => 'owner@example.com',
            'password' => Hash::make('secret'),
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'starter')->value('id'),
        ]);

        $this->postIpn($this->payload([
            'cvendthru' => (string) $user->id,
            'ccustemail' => 'someone-else@example.com',
            'ctransaction' => 'SALE',
            'ctransreceipt' => 'RCPT-10',
            'ctranstime' => '1700000800',
        ]))->assertOk();

        // The id was ignored; the sale created a separate account for the buyer.
        $this->assertSame(2, User::count());
        $this->assertNull($user->fresh()->subscription_expires_at, 'cvendthru must not touch another account');
    }

    public function test_empty_ipn_secret_returns_500_and_alerts(): void
    {
        config(['jvzoo.ipn_secret' => '']);
        \Illuminate\Support\Facades\Log::spy();

        $this->postIpn($this->payload())->assertStatus(500);

        $this->assertDatabaseCount('jvzoo_ipn_events', 0);
        $this->assertDatabaseCount('users', 0);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->atLeast()->once();
    }

    public function test_repeated_bad_signatures_are_throttled_and_alerted(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        $fields = $this->payload();
        $fields['cverify'] = 'DEADBEEF';

        for ($i = 0; $i < 5; $i++) {
            $this->postIpn($fields)->assertStatus(403);
        }

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->atLeast()->once();

        for ($i = 0; $i < 30; $i++) {
            $response = $this->postIpn($fields);
        }

        $this->assertSame(429, $response->getStatusCode());
    }

    public function test_upsell_sale_is_linked_by_parent_receipt(): void
    {
        $this->postIpn($this->payload())->assertOk();

        // Pro upsell arrives with the Starter receipt as cupsellreceipt and a different email.
        $this->postIpn($this->payload([
            'ctransaction' => 'SALE',
            'cproditem' => '222',
            'ccustemail' => 'other-address@example.com',
            'cupsellreceipt' => 'RCPT-1',
            'ctransreceipt' => 'RCPT-UPSELL',
            'ctranstime' => '1700000800',
        ]))->assertOk();

        $this->assertSame(1, User::count());
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('pro', $user->plan->slug);
        $this->assertSame('222', $user->subscription_product_id);
    }

    public function test_lower_tier_sale_does_not_downgrade(): void
    {
        $this->postIpn($this->payload(['cproditem' => '222', 'ccustemail' => 'pro@example.com', 'ctransreceipt' => 'RCPT-PRO']))->assertOk();

        // A Starter SALE arrives for the same buyer afterwards.
        $this->postIpn($this->payload([
            'ctransaction' => 'SALE',
            'cproditem' => '111',
            'ccustemail' => 'pro@example.com',
            'ctransreceipt' => 'RCPT-STARTER-AGAIN',
            'ctranstime' => '1700000900',
        ]))->assertOk();

        $user = User::where('email', 'pro@example.com')->firstOrFail();
        $this->assertSame('pro', $user->plan->slug, 'A lower-tier SALE must not downgrade a Pro account.');
    }

    public function test_bill_for_a_non_rebilling_product_is_flagged(): void
    {
        config(['jvzoo.products.333' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => null, 'grace_days' => 0]]);

        $this->postIpn($this->payload(['cproditem' => '333', 'ccustemail' => 'trial@example.com', 'ctransreceipt' => 'RCPT-TRIAL']))->assertOk();

        $this->postIpn($this->payload([
            'ctransaction' => 'BILL',
            'cproditem' => '333',
            'ccustemail' => 'trial@example.com',
            'ctransreceipt' => 'RCPT-TRIAL',
            'ctranstime' => '1700001000',
        ]))->assertOk();

        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'jvzoo',
            'reason' => 'non_rebilling_product',
            'event_kind' => 'jvzoo_ipn',
        ]);
    }

    public function test_bill_for_a_non_current_product_is_flagged(): void
    {
        $this->postIpn($this->payload(['cproditem' => '222', 'ccustemail' => 'pro@example.com', 'ctransreceipt' => 'RCPT-PRO2']))->assertOk();

        $this->postIpn($this->payload([
            'ctransaction' => 'BILL',
            'cproditem' => '111',
            'ccustemail' => 'pro@example.com',
            'ctransreceipt' => 'RCPT-PRO2',
            'ctranstime' => '1700001100',
        ]))->assertOk();

        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'jvzoo',
            'reason' => 'bill_for_other_product',
        ]);
    }

    public function test_mode_b_trial_then_separate_monthly_product(): void
    {
        config(['jvzoo.products' => [
            '111' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => null, 'grace_days' => 0],
            '112' => ['plan' => 'starter', 'initial_days' => 0, 'renewal_days' => 30, 'grace_days' => 0],
        ]]);

        $this->postIpn($this->payload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));

        // The separate $15/month product is bought after the trial.
        $this->postIpn($this->payload([
            'ctransaction' => 'SALE',
            'cproditem' => '112',
            'ctransreceipt' => 'RCPT-MONTHLY',
            'ctranstime' => '1700001200',
        ]))->assertOk();

        $user->refresh();
        $this->assertSame('starter', $user->plan->slug);
        $this->assertSame('112', $user->subscription_product_id);
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));
    }

    public function test_sale_never_shortens_an_existing_expiry(): void
    {
        $user = User::create([
            'first_name' => 'Long',
            'last_name' => 'Term',
            'email' => 'long@example.com',
            'password' => Hash::make('secret'),
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'starter')->value('id'),
            'subscription_expires_at' => now()->addDays(90),
        ]);

        $this->postIpn($this->payload(['ccustemail' => 'long@example.com', 'ctransreceipt' => 'RCPT-LONG']))->assertOk();

        $user->refresh();
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(90)->subMinute(), now()->addDays(90)->addMinute()));
    }

    public function test_resend_set_password_is_enumeration_safe_and_records_mail_failures(): void
    {
        $this->postIpn($this->payload())->assertOk();

        // Unknown address: same 200 message, no token created.
        $this->postJson('/api/set-password/resend', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If that address has an account, a new link has been sent.');

        // Known address: 200, token issued.
        $this->postJson('/api/set-password/resend', ['email' => 'jane@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If that address has an account, a new link has been sent.');

        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'jane@example.com']);

        // Mail failure -> 200 still, dead-letter row recorded.
        \Illuminate\Support\Facades\Mail::shouldReceive('raw')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson('/api/set-password/resend', ['email' => 'jane@example.com'])->assertOk();

        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'system',
            'event_kind' => 'set_password_mail',
            'reason' => 'mail_failed',
        ]);
    }

    public function test_resend_set_password_is_throttled_per_email_address(): void
    {
        $this->postIpn($this->payload())->assertOk();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/set-password/resend', ['email' => 'jane@example.com'])->assertOk();
        }

        // 4th request inside the 10-minute window: same enumeration-safe 200,
        // but nothing is sent (no mail, no new token).
        \Illuminate\Support\Facades\Mail::shouldReceive('raw')->never();

        $this->postJson('/api/set-password/resend', ['email' => 'jane@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If that address has an account, a new link has been sent.');

        // A different address is unaffected by the first address's limit.
        $this->postJson('/api/set-password/resend', ['email' => 'nobody@example.com'])->assertOk();
    }

    public function test_set_password_token_lifetime_is_days_not_minutes(): void
    {
        $this->assertGreaterThanOrEqual(1440, (int) config('auth.passwords.users.expire'));
    }

    public function test_profile_exposes_the_configured_product_price_not_the_raw_amount(): void
    {
        config(['jvzoo.products.111' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => 30, 'grace_days' => 2, 'price' => 3.00]]);

        $this->postIpn($this->payload(['ctransamount' => '300']))->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/user/profile')->assertOk();

        $response->assertJsonPath('subscription.price', 3);
        $response->assertJsonPath('subscription.product_id', '111');
        $this->assertArrayNotHasKey('subscription_price_paid', $response->json());
    }

    public function test_set_password_endpoint_accepts_a_broker_token(): void
    {
        $this->postIpn($this->payload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);

        $this->postJson('/api/set-password', [
            'email' => 'jane@example.com',
            'token' => $token,
            'password' => 'NewStrongPass123!',
            'password_confirmation' => 'NewStrongPass123!',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewStrongPass123!', $user->fresh()->password));

        $this->postJson('/api/set-password', [
            'email' => 'jane@example.com',
            'token' => 'wrong-token',
            'password' => 'AnotherPass123!',
            'password_confirmation' => 'AnotherPass123!',
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_set_password_token');
    }

    /**
     * Live product wiring (owner 2026-12-22): product 463081 is the single
     * Dissemify SaaS product — $3 trial for 7 days, then a $15/month starter
     * rebill. Uses the REAL config/jvzoo.php products map.
     */
    public function test_live_product_463081_is_a_7_day_starter_trial_that_rebills_monthly_at_15(): void
    {
        config(['jvzoo.products' => (require config_path('jvzoo.php'))['products']]);

        $product = config('jvzoo.products.463081');
        $this->assertSame('starter', $product['plan']);
        $this->assertSame(7, $product['initial_days']);
        $this->assertSame(30, $product['renewal_days']);
        $this->assertEquals(15.00, $product['price']);

        // SALE: trial account, 7 days.
        $this->postIpn($this->payload(['cproditem' => '463081', 'ctransamount' => '3.00', 'ctransreceipt' => 'RCPT-LIVE-1']))->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('starter', $user->plan->slug);
        $this->assertSame('463081', $user->subscription_product_id);
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));

        // Account page price source: the profile subscription block reads the
        // configured product price ($15), never the raw ctransamount.
        $this->actingAs($user, 'sanctum')->getJson('/api/user/profile')
            ->assertOk()
            ->assertJsonPath('subscription.price', 15)
            ->assertJsonPath('plan.slug', 'starter');

        // BILL: rebill extends by 30 days and resets the monthly credits.
        $user->update(['reveal_monthly_credits' => 5, 'ai_gen_monthly_credits' => 1]);
        $expiryBefore = $user->subscription_expires_at->copy();

        $this->postIpn($this->payload([
            'cproditem' => '463081',
            'ctransaction' => 'BILL',
            'ctransamount' => '15.00',
            'ctransreceipt' => 'RCPT-LIVE-2',
        ]))->assertOk();

        $user->refresh();
        $this->assertTrue($user->subscription_expires_at->between($expiryBefore->copy()->addDays(30)->subMinute(), $expiryBefore->copy()->addDays(30)->addMinute()));
        $this->assertSame(300, $user->reveal_monthly_credits);
        $this->assertSame(300, $user->ai_gen_monthly_credits);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->count());
    }

    private function useLiveProducts(): void
    {
        config(['jvzoo.products' => (require config_path('jvzoo.php'))['products']]);
    }

    /**
     * Live upsell (owner 2026-12-22): Starter trial 463081, then the Pro upsell
     * 470785 ($39/month) carrying the Starter receipt in cupsellreceipt.
     */
    public function test_live_upsell_pro_470785_after_starter_trial_leaves_one_account_on_pro(): void
    {
        $this->useLiveProducts();

        $proProduct = config('jvzoo.products.470785');
        $this->assertSame('pro', $proProduct['plan']);
        $this->assertSame(0, $proProduct['initial_days']);
        $this->assertSame(30, $proProduct['renewal_days']);
        $this->assertEquals(39.00, $proProduct['price']);

        // 1. Starter trial sale.
        $this->postIpn($this->payload([
            'cproditem' => '463081', 'ctransamount' => '3.00',
            'ctransreceipt' => 'TRIAL-1', 'ctranstime' => '1700000000',
        ]))->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('starter', $user->plan->slug);

        // 2. Pro upsell sale, parent receipt = the Starter receipt.
        $this->postIpn($this->payload([
            'cproditem' => '470785', 'ctransamount' => '39.00',
            'ctransreceipt' => 'PRO-1', 'ctranstime' => '1700000100',
            'cupsellreceipt' => 'TRIAL-1',
        ]))->assertOk();

        $this->assertSame(1, User::count(), 'the upsell must land on the same account');
        $user->refresh();
        $this->assertSame('pro', $user->plan->slug);
        $this->assertSame('470785', $user->subscription_product_id);
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));
        $this->assertSame(1000, $user->reveal_monthly_credits);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->count());
    }

    /**
     * A late Starter BILL arriving after the Pro upgrade must not downgrade the
     * account (flagged as bill_for_other_product, expiry unchanged).
     */
    public function test_late_starter_bill_after_pro_upgrade_is_flagged_and_does_not_downgrade(): void
    {
        $this->useLiveProducts();

        $this->postIpn($this->payload([
            'cproditem' => '463081', 'ctransamount' => '3.00',
            'ctransreceipt' => 'TRIAL-1', 'ctranstime' => '1700000000',
        ]))->assertOk();
        $this->postIpn($this->payload([
            'cproditem' => '470785', 'ctransamount' => '39.00',
            'ctransreceipt' => 'PRO-1', 'ctranstime' => '1700000100',
            'cupsellreceipt' => 'TRIAL-1',
        ]))->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $expiryBefore = $user->subscription_expires_at->copy();

        // Late Starter BILL for the old product.
        $this->postIpn($this->payload([
            'cproditem' => '463081', 'ctransaction' => 'BILL', 'ctransamount' => '15.00',
            'ctransreceipt' => 'TRIAL-1', 'ctranstime' => '1700600000',
        ]))->assertOk();

        $user->refresh();
        $this->assertSame('pro', $user->plan->slug, 'a late Starter BILL must not downgrade Pro');
        $this->assertSame('470785', $user->subscription_product_id);
        $this->assertTrue($user->subscription_expires_at->equalTo($expiryBefore), 'a late Starter BILL must not touch the Pro expiry');
        $this->assertNull($user->suspended_at);
        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'jvzoo',
            'reason' => 'bill_for_other_product',
        ]);
    }

    /**
     * A late Starter refund after the Pro upgrade must not suspend Pro.
     */
    public function test_late_starter_refund_after_pro_upgrade_does_not_suspend_pro(): void
    {
        $this->useLiveProducts();

        $this->postIpn($this->payload([
            'cproditem' => '463081', 'ctransamount' => '3.00',
            'ctransreceipt' => 'TRIAL-1', 'ctranstime' => '1700000000',
        ]))->assertOk();
        $this->postIpn($this->payload([
            'cproditem' => '470785', 'ctransamount' => '39.00',
            'ctransreceipt' => 'PRO-1', 'ctranstime' => '1700000100',
            'cupsellreceipt' => 'TRIAL-1',
        ]))->assertOk();

        // Late refund of the Starter trial product.
        $this->postIpn($this->payload([
            'cproditem' => '463081', 'ctransaction' => 'RFND', 'ctransamount' => '3.00',
            'ctransreceipt' => 'TRIAL-1', 'ctranstime' => '1700600000',
        ]))->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('pro', $user->plan->slug);
        $this->assertSame('470785', $user->subscription_product_id);
        $this->assertNull($user->suspended_at, 'a Starter refund must not suspend the Pro account');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->count());
    }

    /**
     * Out-of-order delivery: the Pro upsell arrives before the Starter trial it
     * references. The Pro sale creates the account; the late Starter SALE is a
     * lower tier and must be ignored (one account, still Pro).
     */
    public function test_pro_upsell_arriving_before_the_starter_sale_ends_on_pro(): void
    {
        $this->useLiveProducts();

        // Pro first; its parent receipt (TRIAL-LATE) is not stored yet.
        $this->postIpn($this->payload([
            'cproditem' => '470785', 'ctransamount' => '39.00',
            'ctransreceipt' => 'PRO-EARLY', 'ctranstime' => '1700000000',
            'cupsellreceipt' => 'TRIAL-LATE',
        ]))->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('pro', $user->plan->slug);
        $proExpiry = $user->subscription_expires_at->copy();

        // The Starter trial sale arrives late.
        $this->postIpn($this->payload([
            'cproditem' => '463081', 'ctransamount' => '3.00',
            'ctransreceipt' => 'TRIAL-LATE', 'ctranstime' => '1700000100',
        ]))->assertOk();

        $this->assertSame(1, User::count(), 'the late Starter sale must not create a second account');
        $user->refresh();
        $this->assertSame('pro', $user->plan->slug, 'a late Starter sale must not downgrade Pro');
        $this->assertSame('470785', $user->subscription_product_id);
        $this->assertTrue($user->subscription_expires_at->equalTo($proExpiry), 'the late Starter sale must not shorten the Pro expiry');
        $this->assertSame(1000, $user->reveal_monthly_credits);

        // The late Starter SALE is recorded as ignored.
        $late = \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->where('receipt', 'TRIAL-LATE')->first();
        $this->assertSame('ignored', $late->status);
    }

    // ---- atomic stale-event claim / BILL idempotency -------------------------

    public function test_two_stale_retries_produce_one_reprocess(): void
    {
        $f = $this->payload();
        $key = hash('sha256', 'RCPT-1|SALE|1700000000');

        \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->insert([
            'event_key' => $key, 'receipt' => 'RCPT-1', 'transaction_type' => 'SALE',
            'product_id' => '111', 'status' => 'received', 'payload' => json_encode($f),
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ]);

        $this->postIpn($f)->assertOk()->assertJsonPath('reprocessed', true);
        $this->postIpn($f)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('users', 1);
        $this->assertSame('processed', \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->where('event_key', $key)->value('status'));
    }

    public function test_a_concurrently_claimed_event_is_answered_as_duplicate(): void
    {
        $f = $this->payload();
        $key = hash('sha256', 'RCPT-1|SALE|1700000000');

        // Another request just claimed it: status processing, fresh timestamp.
        \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->insert([
            'event_key' => $key, 'receipt' => 'RCPT-1', 'transaction_type' => 'SALE',
            'product_id' => '111', 'status' => 'processing', 'payload' => json_encode($f),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postIpn($f)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_stale_processing_row_is_reclaimed_after_ten_minutes(): void
    {
        $f = $this->payload();
        $key = hash('sha256', 'RCPT-1|SALE|1700000000');

        \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->insert([
            'event_key' => $key, 'receipt' => 'RCPT-1', 'transaction_type' => 'SALE',
            'product_id' => '111', 'status' => 'processing', 'payload' => json_encode($f),
            'created_at' => now()->subMinutes(12), 'updated_at' => now()->subMinutes(11),
        ]);

        $this->postIpn($f)->assertOk()->assertJsonPath('reprocessed', true);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_fresh_processing_row_is_not_reclaimed(): void
    {
        $f = $this->payload();
        $key = hash('sha256', 'RCPT-1|SALE|1700000000');

        \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->insert([
            'event_key' => $key, 'receipt' => 'RCPT-1', 'transaction_type' => 'SALE',
            'product_id' => '111', 'status' => 'processing', 'payload' => json_encode($f),
            'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5),
        ]);

        $this->postIpn($f)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_crashed_bill_is_not_applied_twice(): void
    {
        $this->postIpn($this->payload(['ctransreceipt' => 'RCPT-B1', 'ctranstime' => '1700002000']))->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        $bill = $this->payload([
            'ctransaction' => 'BILL', 'ctransreceipt' => 'RCPT-B1', 'ctranstime' => '1700600000',
        ]);
        $this->postIpn($bill)->assertOk();

        $user->refresh();
        $expiryAfterBill = $user->subscription_expires_at->copy();
        $billKey = hash('sha256', 'RCPT-B1|BILL|1700600000');
        $this->assertSame($billKey, $user->jvzoo_bill_event_key);

        // Simulate a crash after the user update but before the event row was
        // saved as processed: the row sits in `processing` and is reclaimed.
        \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')
            ->where('event_key', $billKey)
            ->update(['status' => 'processing', 'updated_at' => now()->subMinutes(11)]);

        $this->postIpn($bill)->assertOk()->assertJsonPath('reprocessed', true);

        $user->refresh();
        $this->assertTrue($user->subscription_expires_at->equalTo($expiryAfterBill), 'a reclaimed BILL must not extend twice');
        $this->assertSame('processed', \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->where('event_key', $billKey)->value('status'));
    }

    // ---- cvendthru mismatch alert -------------------------------------------

    public function test_cvendthru_mismatch_is_dead_lettered_and_alerted_but_email_lookup_still_applies(): void
    {
        $this->postIpn($this->payload(['ccustemail' => 'victim@example.com', 'ctransreceipt' => 'V-1']))->assertOk();
        $victim = User::where('email', 'victim@example.com')->firstOrFail();
        $victimExpiry = $victim->subscription_expires_at->copy();
        $victimProduct = $victim->subscription_product_id;

        $this->postIpn($this->payload([
            'ccustemail' => 'attacker@example.com', 'ctransreceipt' => 'A-1',
            'ctranstime' => '1700000500', 'cvendthru' => (string) $victim->id,
        ]))->assertOk();

        $row = \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')
            ->where('reason', 'cvendthru_email_mismatch')->first();
        $this->assertNotNull($row, 'the mismatch must be dead-lettered');
        $this->assertStringEndsWith(':cvendthru', $row->event_id);

        $meta = json_decode((string) $row->metadata, true);
        $this->assertSame($victim->id, (int) $meta['cvendthru_user_id']);
        $this->assertArrayNotHasKey('email', $meta, 'identifiers only — no emails in the alert');
        $this->assertStringNotContainsString('@', (string) $row->metadata);

        // The email lookup still applies: the buyer got their own account.
        $buyer = User::where('email', 'attacker@example.com')->first();
        $this->assertNotNull($buyer);
        $this->assertNotSame($victim->id, $buyer->id);
        $victim->refresh();
        $this->assertTrue($victim->subscription_expires_at->equalTo($victimExpiry), 'the victim account must be untouched');
        $this->assertSame($victimProduct, $victim->subscription_product_id);
    }

    // ---- strict payload shape -----------------------------------------------

    public function test_payload_missing_a_required_field_is_persisted_acknowledged_and_dead_lettered(): void
    {
        $f = $this->payload();
        unset($f['ctransreceipt']);
        $f = $this->signed($f);

        $this->postIpn($f)->assertOk()->assertJsonPath('invalid', true);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('jvzoo_ipn_events', ['status' => 'invalid', 'error' => 'missing_field:ctransreceipt']);
        $this->assertDatabaseHas('payment_unfulfilled_events', ['reason' => 'missing_field:ctransreceipt']);
    }

    public function test_invalid_transaction_type_is_rejected_as_invalid_shape(): void
    {
        $this->postIpn($this->payload(['ctransaction' => 'BOGUS']))->assertOk()->assertJsonPath('invalid', true);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('jvzoo_ipn_events', ['status' => 'invalid', 'error' => 'invalid_transaction_type']);
        $this->assertDatabaseHas('payment_unfulfilled_events', ['reason' => 'invalid_transaction_type']);
    }

    public function test_non_numeric_product_id_is_rejected_as_invalid_shape(): void
    {
        $this->postIpn($this->payload(['cproditem' => 'ABC']))->assertOk()->assertJsonPath('invalid', true);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('jvzoo_ipn_events', ['status' => 'invalid', 'error' => 'invalid_product_id']);
    }

    public function test_non_numeric_amount_is_rejected_as_invalid_shape(): void
    {
        $this->postIpn($this->payload(['ctransamount' => 'ten']))->assertOk()->assertJsonPath('invalid', true);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('jvzoo_ipn_events', ['status' => 'invalid', 'error' => 'invalid_amount']);
    }

    public function test_unexpected_cprodtype_alerts_but_still_processes(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        $this->postIpn($this->payload(['cprodtype' => 'LIFETIME']))->assertOk();

        $this->assertDatabaseCount('users', 1);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => is_string($message) && str_contains($message, 'unexpected_cprodtype'))
            ->atLeast()->once();
    }

    public function test_unexpected_payment_method_alerts_but_still_processes(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        $this->postIpn($this->payload(['ctranspaymentmethod' => 'bitcoin']))->assertOk();

        $this->assertDatabaseCount('users', 1);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => is_string($message) && str_contains($message, 'unexpected_ctranspaymentmethod'))
            ->atLeast()->once();
    }

    // ---- payload fixtures ---------------------------------------------------

    public function test_both_amount_styles_are_accepted(): void
    {
        $this->postIpn($this->payload(['ctransamount' => '300', 'ccustemail' => 'cents@example.com', 'ctransreceipt' => 'AMT-1']))->assertOk();
        $this->postIpn($this->payload(['ctransamount' => '3.00', 'ccustemail' => 'dollars@example.com', 'ctransreceipt' => 'AMT-2']))->assertOk();

        $this->assertSame(2, User::count());
    }

    public function test_trailing_space_name_is_trimmed_on_the_account(): void
    {
        $this->postIpn($this->payload(['ccustname' => 'Jane Buyer ']))->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('Jane', $user->first_name);
        $this->assertSame('Buyer', $user->last_name);
    }

    public function test_utf8_and_apostrophe_names_are_accepted(): void
    {
        $this->postIpn($this->payload([
            'ccustname' => "José O'Brien", 'ccustemail' => 'jose@example.com', 'ctransreceipt' => 'UTF-1',
        ]))->assertOk();

        $user = User::where('email', 'jose@example.com')->firstOrFail();
        $this->assertSame('José', $user->first_name);
        $this->assertSame("O'Brien", $user->last_name);
    }

    public function test_empty_ccustemail_is_dead_lettered_as_missing_email(): void
    {
        $this->postIpn($this->payload(['ccustemail' => '', 'ctransreceipt' => 'NO-EMAIL']))->assertOk();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('payment_unfulfilled_events', ['reason' => 'missing_email']);
    }

    public function test_very_long_cvendthru_is_ignored_safely(): void
    {
        $long = str_repeat('7', 40);

        $this->postIpn($this->payload([
            'ccustemail' => 'longcv@example.com', 'ctransreceipt' => 'CV-1', 'cvendthru' => $long,
        ]))->assertOk();

        $user = User::where('email', 'longcv@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame(1, User::count());
    }

    // ---- jvzoo:events command ------------------------------------------------

    public function test_jvzoo_events_lists_recent_events_and_masks_the_payload(): void
    {
        $this->postIpn($this->payload())->assertOk();

        \Illuminate\Support\Facades\Artisan::call('jvzoo:events');
        $list = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('RCPT-1', $list);
        $this->assertStringContainsString('SALE', $list);
        $this->assertStringContainsString('processed', $list);
        $this->assertStringContainsString('3.00', $list);

        $event = \Illuminate\Support\Facades\DB::table('jvzoo_ipn_events')->first();
        $original = json_decode((string) $event->payload, true);

        \Illuminate\Support\Facades\Artisan::call('jvzoo:events', ['--show' => $event->event_key]);
        $show = \Illuminate\Support\Facades\Artisan::output();

        $this->assertStringContainsString('j***@example.com', $show);
        $this->assertStringContainsString('********', $show);
        $this->assertStringNotContainsString('jane@example.com', $show);
        $this->assertStringNotContainsString((string) $original['cverify'], $show);
        $this->assertStringContainsString('RCPT-1', $show);
    }

    // ---- U3: BILL clears a suspension (recovered INSF retry) -----------------

    public function test_bill_clears_a_suspension_and_renews_the_subscription(): void
    {
        $this->postIpn($this->payload(['ctransreceipt' => 'RCPT-U3-1', 'ctranstime' => '1700000000']))->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        $user->update(['suspended_at' => now(), 'suspended_reason' => 'INSF']); // earlier INSF

        $this->postIpn($this->payload([
            'ctransaction' => 'BILL', 'ctransreceipt' => 'RCPT-U3-1', 'ctranstime' => '1700600000',
        ]))->assertOk();

        $user->refresh();
        $this->assertNull($user->suspended_at, 'a successful BILL must clear the suspension');
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(37)->subMinute(), now()->addDays(37)->addMinute()));
    }

    // ---- U4: expired higher tier can be replaced by a lower tier ------------

    public function test_expired_pro_buyer_can_buy_starter(): void
    {
        $pro = SubscriptionPlan::where('slug', 'pro')->firstOrFail();
        $user = User::create([
            'first_name' => 'Expired',
            'last_name' => 'Pro',
            'email' => 'expired-pro@example.com',
            'password' => Hash::make('secret'),
            'subscription_plan_id' => $pro->id,
            'subscription_product_id' => '222',
            'subscription_expires_at' => now()->subDays(5),
        ]);

        $this->postIpn($this->payload([
            'ccustemail' => 'expired-pro@example.com', 'cproditem' => '111',
            'ctransreceipt' => 'RCPT-U4-1', 'ctranstime' => '1700000100',
        ]))->assertOk();

        $user->refresh();
        $this->assertSame('starter', $user->plan->slug, 'an expired Pro buyer returning to Starter must be granted Starter');
        $this->assertSame('111', $user->subscription_product_id);
        $this->assertTrue($user->subscription_expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
    }

    // ---- U6: jvzoo replay keeps the stored IPN row in sync -------------------

    public function test_replay_of_a_jvzoo_dead_letter_marks_the_stored_event_processed(): void
    {
        // Unknown product -> dead-letter + stored event unknown_product.
        $this->postIpn($this->payload(['cproditem' => '999', 'ctransreceipt' => 'RCPT-U6-1', 'ctranstime' => '1700000100']))->assertOk();

        $row = \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->first();
        $this->assertSame('unknown_product', $row->reason);

        // Fix the config, then replay.
        config(['jvzoo.products.999' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => 30, 'grace_days' => 3]]);

        \Illuminate\Support\Facades\Artisan::call('payments:unfulfilled', [
            '--replay' => 'jvzoo:' . $row->event_id,
            '--confirm' => true,
        ]);

        $this->assertDatabaseHas('payment_unfulfilled_events', ['event_id' => $row->event_id, 'status' => 'replayed']);
        $this->assertDatabaseHas('jvzoo_ipn_events', ['event_key' => $row->event_id, 'status' => 'processed']);
        $this->assertSame(1, User::where('email', 'jane@example.com')->count());
    }

    // ---- U8: password reset revokes Sanctum tokens ---------------------------

    public function test_set_password_revokes_existing_sanctum_tokens(): void
    {
        $this->postIpn($this->payload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        $user->createToken('old-session');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('personal_access_tokens')->count());

        $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);

        $this->postJson('/api/set-password', [
            'email' => 'jane@example.com',
            'token' => $token,
            'password' => 'NewStrongPass123!',
            'password_confirmation' => 'NewStrongPass123!',
        ])->assertOk();

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('personal_access_tokens')->count(), 'password reset must revoke existing tokens');
    }

    // ---- config: set-password link is absolute -------------------------------

    public function test_set_password_url_is_absolute(): void
    {
        $url = (string) config('jvzoo.set_password_url');
        $this->assertStringStartsWith('http', $url);
        $this->assertStringEndsWith('/set-password', $url);
    }

    // ---- two concurrent BILLs must stack the renewal period -------------------

    /**
     * Run JvzooIpnProcessor::process() for several payloads in separate PHP
     * processes that start at the same instant (real DB concurrency).
     */
    private function spawnBillProcesses(array $specs): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psb_child_bill.php';
        $base = var_export(base_path(), true);

        $code = <<<PHP
<?php
require {$base} . '/vendor/autoload.php';
\$app = require {$base} . '/bootstrap/app.php';
\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
[, \$payload, \$key, \$startAt, \$productsJson] = array_pad(\$argv, 5, '');
if (\$productsJson !== '') { config(['jvzoo.products' => json_decode(\$productsJson, true)]); }
\$w = ((float) \$startAt) - microtime(true);
if (\$w > 0) { usleep((int) (\$w * 1_000_000)); }
try {
    echo json_encode(['status' => app(App\\Services\\Jvzoo\\JvzooIpnProcessor::class)->process(json_decode(\$payload, true), \$key)]);
} catch (Throwable \$e) {
    echo json_encode(['error' => get_class(\$e) . ': ' . \$e->getMessage()]);
}
PHP;

        file_put_contents($path, $code);

        $startAt = microtime(true) + 1.5;

        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'people_search_gui_test',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ]);

        $procs = [];
        $pipes = [];

        foreach ($specs as $i => $spec) {
            $cmd = [PHP_BINARY, $path, json_encode($spec['payload']), $spec['key'], (string) $startAt, json_encode(config('jvzoo.products'))];
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), $env);
        }

        $out = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipes[$i][1]);
            $stderr = stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            proc_close($proc);
            $out[$i] = json_decode(trim((string) $stdout), true) ?? ['status' => 0, 'raw' => $stdout, 'stderr' => $stderr];
        }

        return $out;
    }

    // ---- suspension reason: BILL only lifts INSF -------------------------------

    public function test_refund_suspension_survives_a_later_bill(): void
    {
        $this->postIpn($this->payload())->assertOk();
        $this->postIpn($this->payload(['ctransaction' => 'RFND', 'ctranstime' => '1700500000']))->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertNotNull($user->suspended_at);
        $this->assertSame('RFND', $user->suspended_reason);

        $this->postIpn($this->payload(['ctransaction' => 'BILL', 'ctranstime' => '1700600000']))->assertOk();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->suspended_at, 'BILL must not lift a refund suspension');
        $this->assertSame('RFND', $fresh->suspended_reason);
    }

    public function test_insf_suspension_is_lifted_by_a_later_bill(): void
    {
        $this->postIpn($this->payload())->assertOk();
        $this->postIpn($this->payload(['ctransaction' => 'INSF', 'ctranstime' => '1700500000']))->assertOk();

        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('INSF', $user->suspended_reason);

        $this->postIpn($this->payload(['ctransaction' => 'BILL', 'ctranstime' => '1700600000']))->assertOk();

        $fresh = $user->fresh();
        $this->assertNull($fresh->suspended_at, 'a recovered rebill lifts an INSF suspension');
        $this->assertNull($fresh->suspended_reason);
    }

    public function test_two_concurrent_bills_stack_the_renewal_period(): void
    {
        $this->postIpn($this->payload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $before = $user->subscription_expires_at->copy();

        $results = $this->spawnBillProcesses([
            ['payload' => $this->payload(['ctransaction' => 'BILL', 'ctranstime' => '1700600000']), 'key' => 'bill-a'],
            ['payload' => $this->payload(['ctransaction' => 'BILL', 'ctranstime' => '1700600001']), 'key' => 'bill-b'],
        ]);

        $this->assertArrayNotHasKey('error', $results[0], json_encode($results[0]));
        $this->assertArrayNotHasKey('error', $results[1], json_encode($results[1]));
        $this->assertSame('processed', $results[0]['status']);
        $this->assertSame('processed', $results[1]['status']);

        $expected = $before->copy()->addDays(60);
        $actual = $user->fresh()->subscription_expires_at;

        $this->assertTrue(
            $actual->between($expected->copy()->subMinute(), $expected->copy()->addMinute()),
            'two concurrent BILLs must each add 30 days (expected ' . $expected . ', got ' . $actual . ')',
        );
    }
}


