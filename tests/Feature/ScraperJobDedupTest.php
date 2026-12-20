<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\ScraperJob;
use App\Models\ScraperJobSubscriber;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ScraperJobDedupTest extends TestCase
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

        Schema::disableForeignKeyConstraints();

        foreach (['personal_access_tokens', 'scraper_job_subscribers', 'leads', 'scraper_jobs', 'search_history', 'users', 'subscription_plans', 'people'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::enableForeignKeyConstraints();
        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->integer('reveal_monthly_credits');
            $t->integer('monthly_search_limit');
            $t->integer('daily_search_limit')->default(0);
            $t->integer('ai_gen_limit')->default(0);
            $t->integer('max_results_per_query')->default(30);
            $t->decimal('price', 8, 2);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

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
            $t->timestamps();
        });

        Schema::create('people', function ($t) {
            $t->string('id')->primary();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('company')->nullable();
            $t->string('position')->nullable();
            $t->string('location')->nullable();
            $t->string('country_code', 8)->nullable();
            $t->integer('connections')->nullable();
            $t->integer('followers')->nullable();
            $t->boolean('influencer')->default(false);
            $t->string('avatar_url')->nullable();
            $t->string('linkedin_url')->nullable();
            $t->timestamps();
        });

        Schema::create('search_history', function ($t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('query')->nullable();
            $t->json('filters')->nullable();
            $t->integer('results_count')->default(0);
            $t->timestamps();
        });

        Schema::create('scraper_jobs', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('job_uuid', 36);
            $t->string('name')->nullable();
            $t->string('title')->nullable();
            $t->string('company')->nullable();
            $t->string('location')->nullable();
            $t->enum('search_type', ['people', 'company'])->default('people');
            $t->json('search_params')->nullable();
            $t->enum('match_type', ['any', 'all', 'exact'])->default('all');
            $t->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->text('error_message')->nullable();
            $t->integer('progress')->default(0);
            $t->integer('retry_count')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['job_uuid'], 'scraper_jobs_job_uuid_unique');
        });

        Schema::create('leads', function ($t) {
            $t->string('linkedin_url')->primary();
            $t->string('job_uuid', 36)->nullable();
            $t->string('source_name', 500)->nullable();
            $t->string('linkedin_slug')->nullable();
            $t->json('full_data')->nullable();
            $t->string('status')->nullable()->default('pending');
            $t->timestamps();
        });

        Schema::create('scraper_job_subscribers', function ($t) {
            $t->id();
            $t->string('job_uuid', 36);
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
            $t->unique(['job_uuid', 'user_id'], 'scraper_job_subscribers_unique');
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
        foreach ([
            ['starter', 'Starter', 300, 1000, 200, 100, 30, 19.00],
        ] as $p) {
            SubscriptionPlan::create([
                'slug' => $p[0], 'name' => $p[1],
                'reveal_monthly_credits' => $p[2], 'monthly_search_limit' => $p[3],
                'daily_search_limit' => $p[4], 'ai_gen_limit' => $p[5],
                'max_results_per_query' => $p[6], 'price' => $p[7],
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function plan(string $slug): SubscriptionPlan
    {
        return SubscriptionPlan::where('slug', $slug)->firstOrFail();
    }

    private function user(): User
    {
        $plan = $this->plan('starter');
        return User::create([
            'name' => 'Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'subscription_plan_id' => $plan->id,
        ]);
    }

    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function search(User $user, array $overrides = []): TestResponse
    {
        // people table is EMPTY -> local path finds nothing -> creates a scraper job.
        return $this->postJson(
            '/api/people/search',
            array_merge(['name' => 'Wasim', 'allowAdvanceSearch' => true], $overrides),
            $this->authHeaders($user),
        );
    }

    public function test_identical_search_across_users_reuses_job_and_subscribes(): void
    {
        $u1 = $this->user();
        $u2 = $this->user();

        $this->assertNull(Person::query()->where('id', 'x')->value('id'));

        // First user triggers the first job.
        $r1 = $this->search($u1);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');
        $this->assertNotNull($jobUuid1);
        $this->assertSame(1, ScraperJob::count());

        // Force the shared in-process Sanctum RequestGuard to resolve the next
        // request from u2's bearer token (the guard singleton caches the user
        // resolved on the previous request within the same test process).
        Auth::guard('sanctum')->forgetUser();

        // Second user, IDENTICAL search (same fields) -> should reuse, not create.
        $r2 = $this->search($u2);
        $r2->assertStatus(202);
        $jobUuid2 = $r2->json('jobUuid');
        $this->assertSame($jobUuid1, $jobUuid2, 'Identical search must reuse the same job_uuid');

        // Exactly ONE scraper job was created.
        $this->assertSame(1, ScraperJob::count(), 'No duplicate scraper job may be created');

        // Second user is a subscriber of the shared job.
        $this->assertTrue(
            ScraperJobSubscriber::query()->where('job_uuid', $jobUuid1)->where('user_id', $u2->id)->exists(),
            'Second user should be a subscriber of the shared job'
        );
        // Owner is NOT in the subscribers pivot (only non-owner watchers).
        $this->assertFalse(
            ScraperJobSubscriber::query()->where('job_uuid', $jobUuid1)->where('user_id', $u1->id)->exists()
        );
    }

    public function test_identical_search_same_user_reuses_job(): void
    {
        $u = $this->user();

        $r1 = $this->search($u);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');

        $r2 = $this->search($u); // same user repeats identical search
        $r2->assertStatus(202);
        $this->assertSame($jobUuid1, $r2->json('jobUuid'));

        $this->assertSame(1, ScraperJob::count(), 'Same user repeating identical search must not create a duplicate job');
        // Same user is the owner, so no subscriber row.
        $this->assertSame(0, ScraperJobSubscriber::count());
    }

    public function test_different_search_creates_new_job(): void
    {
        $u = $this->user();

        $r1 = $this->search($u, ['name' => 'Wasim']);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');

        // Different name -> different job.
        $r2 = $this->search($u, ['name' => 'Fernando']);
        $r2->assertStatus(202);
        $this->assertNotSame($jobUuid1, $r2->json('jobUuid'));
        $this->assertSame(2, ScraperJob::count());
    }

    public function test_completed_job_is_not_reused_for_new_search(): void
    {
        $u = $this->user();

        $r1 = $this->search($u);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');

        // Simulate the first job completing.
        ScraperJob::query()->where('job_uuid', $jobUuid1)->update(['status' => 'completed']);

        // A NEW search (even identical) after completion -> fresh job (local path
        // would normally serve results, but here people is still empty, so a new
        // scraper job is correct).
        $r2 = $this->search($u);
        $r2->assertStatus(202);
        $this->assertNotSame($jobUuid1, $r2->json('jobUuid'));
        $this->assertSame(2, ScraperJob::count());
    }

    public function test_case_only_variation_reuses_job(): void
    {
        $u = $this->user();

        // First job with name 'wasim' (lowercased by the canonicalizer at storage).
        $r1 = $this->search($u, ['name' => 'wasim']);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');

        // Same tuple, different case ['Wasim'] -> must reuse the same job.
        $r2 = $this->search($u, ['name' => 'Wasim']);
        $r2->assertStatus(202);
        $this->assertSame($jobUuid1, $r2->json('jobUuid'), 'Case-only variation must reuse the same job_uuid');
        $this->assertSame(1, ScraperJob::count());
    }

    public function test_whitespace_only_variation_reuses_job(): void
    {
        $u = $this->user();

        // First job with internal + leading/trailing space variations.
        $r1 = $this->search($u, ['name' => 'Lalith  Jayasinghe']);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');

        // Same tuple, different whitespace + case -> must reuse the same job.
        $r2 = $this->search($u, ['name' => '  LALITH JAYASINGHE  ']);
        $r2->assertStatus(202);
        $this->assertSame($jobUuid1, $r2->json('jobUuid'), 'Whitespace/case variation must reuse the same job_uuid');
        $this->assertSame(1, ScraperJob::count());
    }

    public function test_absent_vs_present_non_empty_creates_new_jobs(): void
    {
        $u = $this->user();

        // A job with no name (absent) and only a company filter.
        $r1 = $this->search($u, ['name' => null, 'company' => 'Acme']);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');

        // A job with the SAME filter set except name is PRESENT and non-empty.
        // Parameter presence changed -> different Serp query -> new job.
        $r2 = $this->search($u, ['name' => 'Wasim', 'company' => 'Acme']);
        $r2->assertStatus(202);
        $this->assertNotSame($jobUuid1, $r2->json('jobUuid'), 'absent vs present-non-empty must create different jobs');
        $this->assertSame(2, ScraperJob::count());
    }

    public function test_absent_and_empty_string_are_equivalent(): void
    {
        $u = $this->user();

        // name ABSENT (null) + company filter.
        $r1 = $this->search($u, ['name' => null, 'company' => 'Acme']);
        $r1->assertStatus(202);
        $jobUuid1 = $r1->json('jobUuid');

        // name PRESENT but empty string + same company filter.
        // Canonicalizer maps '' -> null, so empty and absent are equivalent -> same job.
        $r2 = $this->search($u, ['name' => '', 'company' => 'Acme']);
        $r2->assertStatus(202);
        $this->assertSame($jobUuid1, $r2->json('jobUuid'), 'empty string must be equivalent to absent (null)');
        $this->assertSame(1, ScraperJob::count());
    }
}
