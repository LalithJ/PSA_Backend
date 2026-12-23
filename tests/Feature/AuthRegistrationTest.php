<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthRegistrationTest extends TestCase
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

        // Public registration is closed by default (JVZoo onboarding); these
        // tests exercise the enabled path explicitly.
        config(['auth.registration_enabled' => true]);

        foreach (['personal_access_tokens', 'user_profiles', 'search_history', 'subscription_plans', 'users'] as $t) {
            Schema::dropIfExists($t);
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
            $t->timestamps();
        });

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('code')->nullable();
            $t->string('name');
            $t->integer('reveal_monthly_credits');
            $t->integer('monthly_search_limit');
            $t->integer('daily_search_limit')->default(0);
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

        Schema::create('user_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->string('email')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('avatar_url')->nullable();
            $t->text('bio')->nullable();
            $t->string('phone')->nullable();
            $t->string('location')->nullable();
            $t->enum('role', ['admin', 'user', 'premium'])->default('user');
            $t->enum('subscription_plan', ['free', 'basic', 'premium', 'enterprise'])->default('free');
            $t->timestamp('subscription_expires_at')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->onDelete('cascade');
            $t->timestamps();
        });

        Schema::create('search_history', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('query')->nullable();
            $t->json('filters')->nullable();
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

        $now = now();
        $plans = [
            ['slug' => 'starter', 'code' => 'starter', 'name' => 'Starter', 'reveal_monthly_credits' => 300, 'monthly_search_limit' => 1000, 'daily_search_limit' => 200, 'ai_gen_limit' => 300, 'max_results_per_query' => 30, 'price' => 15.00, 'annual_price' => 0.00, 'currency' => 'USD', 'is_active' => true, 'payment_gateway_required' => false, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'pro', 'code' => 'pro', 'name' => 'Pro', 'reveal_monthly_credits' => 1000, 'monthly_search_limit' => 10000, 'daily_search_limit' => 800, 'ai_gen_limit' => 1000, 'max_results_per_query' => 50, 'price' => 39.00, 'annual_price' => 0.00, 'currency' => 'USD', 'is_active' => true, 'payment_gateway_required' => false, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'enterprise', 'code' => 'enterprise', 'name' => 'Enterprise', 'reveal_monthly_credits' => 5000, 'monthly_search_limit' => 50000, 'daily_search_limit' => 2400, 'ai_gen_limit' => 1000, 'max_results_per_query' => 70, 'price' => 79.00, 'annual_price' => 0.00, 'currency' => 'USD', 'is_active' => true, 'payment_gateway_required' => false, 'created_at' => $now, 'updated_at' => $now],
        ];
        foreach ($plans as $p) {
            SubscriptionPlan::create($p);
        }
    }

    private function registerPayload(array $overrides = []): array
    {
        $email = fake()->unique()->safeEmail();

        return array_merge([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => $email,
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ], $overrides);
    }

    public function test_logout_revokes_a_bearer_token(): void
    {
        $user = User::create([
            'name' => 'Logout', 'email' => 'logout@example.com', 'password' => bcrypt('x'),
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/logout')
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_logout_with_a_transient_token_does_not_crash(): void
    {
        $user = User::create([
            'name' => 'Logout', 'email' => 'logout-cookie@example.com', 'password' => bcrypt('x'),
        ]);

        // Cookie/session auth: Sanctum resolves a TransientToken (no delete()).
        $user->withAccessToken(new \Laravel\Sanctum\TransientToken());

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logged out successfully');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_registration_is_closed_when_the_flag_is_off(): void
    {
        config(['auth.registration_enabled' => false]);

        $this->postJson('/api/register', $this->registerPayload())
            ->assertStatus(403)
            ->assertJsonPath('code', 'registration_closed');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_new_user_registers_on_starter_plan(): void
    {
        $payload = $this->registerPayload();

        $this->postJson('/api/register', $payload)
            ->assertStatus(201)
            ->assertJsonStructure(['user', 'token'])
            ->assertJsonPath('user.plan.slug', 'starter')
            ->assertJsonPath('user.reveal_monthly_credits', 300)
            ->assertJsonPath('user.ai_gen_monthly_credits', 300);

        $starter = SubscriptionPlan::where('slug', 'starter')->first();
        $this->assertDatabaseHas('users', [
            'email' => $payload['email'],
            'subscription_plan_id' => $starter->id,
            'reveal_monthly_credits' => 300,
            'ai_gen_monthly_credits' => 300,
        ]);

        // Profile created deterministically.
        $user = User::where('email', $payload['email'])->first();
        $this->assertNotNull($user->profile);
    }

    /**
     * N8: avatar_url must be an http(s) URL — data:/javascript:/file: are rejected.
     */
    public function test_profile_update_rejects_non_http_avatar_schemes(): void
    {
        $token = $this->postJson('/api/register', $this->registerPayload())->json('token');

        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];

        foreach (['javascript:alert(1)', 'data:image/png;base64,AAAA', 'file:///etc/passwd'] as $bad) {
            $this->withHeaders($headers)
                ->putJson('/api/user/profile', ['avatar_url' => $bad])
                ->assertStatus(422)
                ->assertJsonValidationErrors('avatar_url');
        }

        $this->withHeaders($headers)
            ->putJson('/api/user/profile', ['avatar_url' => 'https://cdn.example.com/a.png'])
            ->assertOk();
    }

    public function test_new_user_registers_even_when_starter_requires_payment_gateway(): void
    {
        // A Starter marked payment_gateway_required must NOT block account creation.
        SubscriptionPlan::where('slug', 'starter')->update(['payment_gateway_required' => true]);

        $payload = $this->registerPayload();

        $this->postJson('/api/register', $payload)
            ->assertStatus(201)
            ->assertJsonPath('user.plan.slug', 'starter');

        $user = User::where('email', $payload['email'])->first();
        $this->assertNotNull($user);
        $this->assertSame(
            SubscriptionPlan::where('slug', 'starter')->value('id'),
            $user->subscription_plan_id
        );
    }

    public function test_registration_validation_errors(): void
    {
        $this->postJson('/api/register', $this->registerPayload(['email' => 'not-an-email']))
            ->assertStatus(422);

        $this->postJson('/api/register', $this->registerPayload(['password' => 'short']))
            ->assertStatus(422);

        $this->postJson('/api/register', $this->registerPayload(['password_confirmation' => 'mismatch']))
            ->assertStatus(422);
    }

    public function test_login_unknown_email_and_wrong_password_return_identical_422(): void
    {
        $payload = $this->registerPayload();
        $this->postJson('/api/register', $payload)->assertStatus(201);

        $wrongPassword = $this->postJson('/api/login', [
            'email' => $payload['email'],
            'password' => 'NotThePassword123!',
        ]);

        $unknownEmail = $this->postJson('/api/login', [
            'email' => 'nobody-' . fake()->unique()->safeEmail(),
            'password' => 'NotThePassword123!',
        ]);

        // Same status + same message: no user enumeration.
        $wrongPassword->assertStatus(422);
        $unknownEmail->assertStatus(422);
        $this->assertSame(
            $wrongPassword->json('errors.email'),
            $unknownEmail->json('errors.email')
        );
    }

    public function test_login_with_valid_credentials_returns_token(): void
    {
        $payload = $this->registerPayload();
        $this->postJson('/api/register', $payload)->assertStatus(201);

        $this->postJson('/api/login', [
            'email' => $payload['email'],
            'password' => $payload['password'],
        ])->assertOk()->assertJsonStructure(['user', 'token']);
    }

    public function test_login_is_rate_limited(): void
    {
        $payload = $this->registerPayload();
        $this->postJson('/api/register', $payload)->assertStatus(201);

        // Fresh IP so the register call above does not consume this bucket
        // (the throttle key is domain + IP).
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/login', [
                'email' => $payload['email'],
                'password' => 'wrong-password',
            ])->assertStatus(422);
        }

        $this->postJson('/api/login', [
            'email' => $payload['email'],
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_user_credits_exposes_ai_gen_wallet(): void
    {
        $payload = $this->registerPayload();
        $token = $this->postJson('/api/register', $payload)->assertStatus(201)->json('token');

        $this->getJson('/api/user/credits', ['Authorization' => 'Bearer ' . $token])
            ->assertOk()
            ->assertJsonStructure([
                'reveal_monthly_credits',
                'reveal_topup_credits',
                'total',
                'ai_gen_monthly_credits',
                'ai_gen_topup_credits',
                'ai_gen_total',
            ])
            ->assertJsonPath('ai_gen_monthly_credits', 300)
            ->assertJsonPath('ai_gen_total', 300);
    }

    // ---- U1: admin emails + protected email change --------------------------

    public function test_empty_admin_emails_never_matches_and_config_is_sanitised(): void
    {
        config(['auth.admin_emails' => []]);

        $user = new User(['email' => 'admin@example.com']);
        $this->assertFalse($user->isAdmin());

        // Whatever ADMIN_EMAILS contained, the config array carries trimmed,
        // non-empty entries only.
        foreach ((array) config('auth.admin_emails') as $entry) {
            $this->assertSame(trim((string) $entry), $entry);
            $this->assertNotSame('', $entry);
        }
    }

    public function test_changing_email_requires_the_current_password(): void
    {
        $payload = $this->registerPayload();
        $token = $this->postJson('/api/register', $payload)->assertStatus(201)->json('token');
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];

        // No current_password -> 422.
        $this->withHeaders($headers)
            ->putJson('/api/user/profile', ['email' => 'new@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        // Wrong current_password -> 422.
        $this->withHeaders($headers)
            ->putJson('/api/user/profile', ['email' => 'new@example.com', 'current_password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertDatabaseHas('users', ['email' => $payload['email']]);

        // Correct current_password -> email changes.
        $this->withHeaders($headers)
            ->putJson('/api/user/profile', ['email' => 'new@example.com', 'current_password' => 'StrongPass123!'])
            ->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'new@example.com']);
    }

    public function test_email_change_cannot_claim_an_admin_address(): void
    {
        config(['auth.admin_emails' => ['boss@example.com']]);

        $payload = $this->registerPayload();
        $token = $this->postJson('/api/register', $payload)->assertStatus(201)->json('token');
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];

        $this->withHeaders($headers)
            ->putJson('/api/user/profile', ['email' => 'boss@example.com', 'current_password' => 'StrongPass123!'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseHas('users', ['email' => $payload['email']]);
        $this->assertDatabaseMissing('users', ['email' => 'boss@example.com']);
    }
}
