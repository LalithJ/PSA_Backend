<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M-B: the authenticated API group is rate limited at 60 requests/minute per
 * user (AppServiceProvider::boot() defines the `api` limiter; routes/api.php
 * applies `throttle:api` to the auth:sanctum group).
 */
class ApiRateLimitTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // no-op: schema is created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['personal_access_tokens', 'users'] as $t) {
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
    }

    private function makeUser(): User
    {
        return User::create([
            'first_name' => 'Rate',
            'last_name' => 'Limited',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
        ]);
    }

    public function test_authenticated_api_allows_60_requests_then_returns_429(): void
    {
        $user = $this->makeUser();

        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/user/credits')
                ->assertOk();
        }

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/user/credits')
            ->assertStatus(429);
    }

    public function test_rate_limit_is_keyed_per_user(): void
    {
        $first = $this->makeUser();
        $second = $this->makeUser();

        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($first, 'sanctum')->getJson('/api/user/credits')->assertOk();
        }
        $this->actingAs($first, 'sanctum')->getJson('/api/user/credits')->assertStatus(429);

        // A different authenticated user has their own bucket.
        $this->actingAs($second, 'sanctum')->getJson('/api/user/credits')->assertOk();
    }

    public function test_unauthenticated_request_is_rejected_before_throttling(): void
    {
        $this->flushHeaders();
        $this->getJson('/api/user/credits')->assertStatus(401);
    }
}
