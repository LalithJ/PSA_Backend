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

        foreach (['search_job_subscribers', 'search_provider_attempts', 'search_jobs', 'personal_access_tokens', 'users'] as $t) {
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

        // Minimal search-jobs schema so the poll endpoint can be exercised.
        Schema::create('search_jobs', function ($t) {
            $t->char('uuid', 36)->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('title')->nullable();
            $t->string('company')->nullable();
            $t->string('location')->nullable();
            $t->string('fingerprint', 64)->nullable();
            $t->string('active_fingerprint', 64)->nullable();
            $t->string('status')->default('pending');
            $t->smallInteger('progress')->default(0);
            $t->string('current_provider')->nullable();
            $t->unsignedBigInteger('current_attempt_id')->nullable();
            $t->string('current_message')->nullable();
            $t->integer('result_count')->default(0);
            $t->string('search_type')->default('people');
            $t->json('search_params')->nullable();
            $t->text('error_summary')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('search_provider_attempts', function ($t) {
            $t->id();
            $t->char('search_job_uuid', 36);
            $t->string('provider');
            $t->unsignedSmallInteger('sequence')->default(1);
            $t->string('status')->default('pending');
            $t->string('provider_reference')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->timestamps();
        });

        Schema::create('search_job_subscribers', function ($t) {
            $t->id();
            $t->char('search_job_uuid', 36);
            $t->unsignedBigInteger('user_id');
            $t->unique(['search_job_uuid', 'user_id']);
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

    private function makeSucceededJob(User $user): string
    {
        $uuid = (string) \Illuminate\Support\Str::uuid();

        \Illuminate\Support\Facades\DB::table('search_jobs')->insert([
            'uuid' => $uuid,
            'user_id' => $user->id,
            'name' => 'poll',
            'status' => 'succeeded',
            'progress' => 100,
            'result_count' => 0,
            'search_type' => 'people',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $uuid;
    }

    /**
     * F4a: poll endpoints use the `poll` bucket (150/min per user) and are
     * excluded from the 60/min `api` bucket.
     */
    public function test_poll_bucket_is_separate_from_the_api_bucket(): void
    {
        $user = $this->makeUser();
        $jobUuid = $this->makeSucceededJob($user);

        for ($i = 0; $i < 150; $i++) {
            $this->actingAs($user, 'sanctum')
                ->getJson("/api/search-jobs/{$jobUuid}")
                ->assertOk();
        }

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/search-jobs/{$jobUuid}")
            ->assertStatus(429);

        // Polling must not have consumed the normal API bucket.
        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/user/credits')
                ->assertOk();
        }

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/user/credits')
            ->assertStatus(429);
    }

    /**
     * F4a: the poll bucket is keyed per user, so one user saturating it does
     * not throttle another.
     */
    public function test_poll_bucket_is_keyed_per_user(): void
    {
        $first = $this->makeUser();
        $second = $this->makeUser();
        $firstJob = $this->makeSucceededJob($first);
        $secondJob = $this->makeSucceededJob($second);

        for ($i = 0; $i < 150; $i++) {
            $this->actingAs($first, 'sanctum')
                ->getJson("/api/search-jobs/{$firstJob}")
                ->assertOk();
        }

        $this->actingAs($first, 'sanctum')
            ->getJson("/api/search-jobs/{$firstJob}")
            ->assertStatus(429);

        $this->actingAs($second, 'sanctum')
            ->getJson("/api/search-jobs/{$secondJob}")
            ->assertOk();
    }
}
