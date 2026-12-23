<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlanFeatureTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // no-op: schema created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['personal_access_tokens', 'users', 'subscription_plans'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->foreignId('subscription_plan_id')->nullable();
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamp('subscription_expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('code')->nullable();
            $t->string('name');
            $t->integer('reveal_monthly_credits');
            $t->integer('monthly_search_limit');
            $t->integer('ai_gen_limit')->default(0);
            $t->integer('max_results_per_query')->default(30);
            $t->decimal('price', 8, 2);
            $t->decimal('annual_price', 8, 2)->default(0);
            $t->string('currency', 3)->default('USD');
            $t->string('stripe_product_id')->nullable();
            $t->string('stripe_monthly_price_id')->nullable();
            $t->string('stripe_annual_price_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('payment_gateway_required')->default(false);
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

        Schema::create('user_profiles', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('phone')->nullable();
            $t->string('location')->nullable();
            $t->text('bio')->nullable();
            $t->timestamps();
        });

        Schema::create('search_history', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('query')->nullable();
            $t->json('filters')->nullable();
            $t->timestamps();
        });

        $now = now();
        $plans = [
            ['slug' => 'starter', 'code' => 'starter', 'name' => 'Starter', 'reveal_monthly_credits' => 300, 'monthly_search_limit' => 1000, 'ai_gen_limit' => 300, 'max_results_per_query' => 30, 'price' => 15.00, 'annual_price' => 0.00, 'currency' => 'USD', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'pro', 'code' => 'pro', 'name' => 'Pro', 'reveal_monthly_credits' => 1000, 'monthly_search_limit' => 10000, 'ai_gen_limit' => 1000, 'max_results_per_query' => 50, 'price' => 39.00, 'annual_price' => 0.00, 'currency' => 'USD', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'enterprise', 'code' => 'enterprise', 'name' => 'Enterprise', 'reveal_monthly_credits' => 5000, 'monthly_search_limit' => 50000, 'ai_gen_limit' => 1000, 'max_results_per_query' => 70, 'price' => 79.00, 'annual_price' => 0.00, 'currency' => 'USD', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'inactive', 'code' => 'inactive', 'name' => 'Inactive', 'reveal_monthly_credits' => 1, 'monthly_search_limit' => 1, 'ai_gen_limit' => 1, 'max_results_per_query' => 1, 'price' => 1.00, 'annual_price' => 1.00, 'currency' => 'USD', 'is_active' => false, 'created_at' => $now, 'updated_at' => $now],
        ];
        foreach ($plans as $p) {
            SubscriptionPlan::create($p);
        }
    }

    private function makeUser(bool $admin = false): User
    {
        $user = User::create([
            'name' => 'Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'starter')->value('id'),
            'reveal_monthly_credits' => 5,
            'ai_gen_monthly_credits' => 0,
        ]);

        if ($admin) {
            config(['auth.admin_emails' => [$user->email]]);
        }

        return $user;
    }

    private function authHeaders(User $user): array
    {
        return [
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    public function test_plans_lists_only_active_plans_ordered_by_price(): void
    {
        $user = $this->makeUser();

        $this->getJson('/api/plans', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(3, 'plans')
            ->assertJsonPath('plans.0.slug', 'starter')
            ->assertJsonPath('plans.0.reveal_monthly_credits', 300)
            ->assertJsonPath('plans.0.ai_gen_limit', 300)
            ->assertJsonPath('plans.0.max_results_per_query', 30)
            ->assertJsonPath('plans.0.price_monthly', 15)
            ->assertJsonPath('plans.0.price_annual', 0)
            ->assertJsonPath('plans.0.currency', 'USD')
            ->assertJsonPath('plans.2.slug', 'enterprise');
    }

    public function test_non_admin_cannot_change_plan(): void
    {
        $user = $this->makeUser();

        // Stripe must never be touched by this endpoint.
        $this->app->instance(\Stripe\StripeClient::class, \Mockery::mock(\Stripe\StripeClient::class));

        $this->putJson('/api/user/subscription', ['plan' => 'enterprise'], $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Plan changes are handled through JVZoo')
            ->assertJsonPath('code', 'plan_changes_via_jvzoo');

        $user->refresh();
        $this->assertSame(
            SubscriptionPlan::where('slug', 'starter')->value('id'),
            $user->subscription_plan_id,
            'A non-admin plan change must not be applied.'
        );
        $this->assertSame(5, $user->reveal_monthly_credits);
    }

    public function test_admin_plan_change_is_refused_too(): void
    {
        $user = $this->makeUser(true);

        $this->app->instance(\Stripe\StripeClient::class, \Mockery::mock(\Stripe\StripeClient::class));

        $this->putJson('/api/user/subscription', ['plan' => 'pro'], $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Plan changes are handled through JVZoo')
            ->assertJsonPath('code', 'plan_changes_via_jvzoo');

        $user->refresh();
        $this->assertSame(
            SubscriptionPlan::where('slug', 'starter')->value('id'),
            $user->subscription_plan_id,
            'Even an admin cannot switch plans in-app: plans are JVZoo only.'
        );
        $this->assertSame(5, $user->reveal_monthly_credits);
    }
}
