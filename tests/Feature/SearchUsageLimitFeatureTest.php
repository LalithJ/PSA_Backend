<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\SearchHistory;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tests the server-side search usage entitlements (daily_search_limit + monthly
 * monthly_search_limit) as enforced on /api/people/search, alongside
 * max_results_per_query.
 */
class SearchUsageLimitFeatureTest extends TestCase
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

        foreach (['search_history', 'revealed_contacts', 'experience', 'education', 'social_profiles', 'personal_access_tokens', 'people', 'users', 'subscription_plans'] as $t) {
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
            $t->timestamps();
        });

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
            $t->timestamps();
        });

        Schema::create('experience', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('company')->nullable();
            $t->string('position')->nullable();
            $t->boolean('current')->default(false);
            $t->timestamps();
        });

        Schema::create('education', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('institution')->nullable();
            $t->date('start_date')->nullable();
            $t->timestamps();
        });

        Schema::create('social_profiles', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('platform')->nullable();
            $t->string('url')->nullable();
            $t->timestamps();
        });

        Schema::create('languages', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('language', 100)->nullable();
            $t->string('proficiency', 100)->nullable();
            $t->timestamps();
        });

        Schema::create('certifications', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('title', 255)->nullable();
            $t->string('issuer', 255)->nullable();
            $t->string('meta', 255)->nullable();
            $t->string('credential_id', 255)->nullable();
            $t->string('credential_url', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('projects', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('title', 255)->nullable();
            $t->string('start_date', 50)->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });

        Schema::create('publications', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('title', 500)->nullable();
            $t->string('subtitle', 500)->nullable();
            $t->string('date', 100)->nullable();
            $t->timestamps();
        });

        Schema::create('volunteer_experience', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('title', 255)->nullable();
            $t->string('organization', 255)->nullable();
            $t->string('cause', 255)->nullable();
            $t->text('info')->nullable();
            $t->string('duration', 255)->nullable();
            $t->string('start_date', 50)->nullable();
            $t->string('end_date', 50)->nullable();
            $t->timestamps();
        });

        Schema::create('honors_and_awards', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('title', 255)->nullable();
            $t->string('date', 100)->nullable();
            $t->text('description')->nullable();
            $t->string('publication', 255)->nullable();
            $t->timestamps();
        });

        Schema::create('recommendations', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->text('text_')->nullable();
            $t->timestamps();
        });

        Schema::create('revealed_contacts', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('person_id');
            $t->string('type');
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
            ['slug' => 'starter', 'name' => 'Starter', 'reveal_monthly_credits' => 300, 'monthly_search_limit' => 1000, 'daily_search_limit' => 200, 'ai_gen_limit' => 300, 'max_results_per_query' => 30, 'price' => 15.00],
            ['slug' => 'pro', 'name' => 'Pro', 'reveal_monthly_credits' => 1000, 'monthly_search_limit' => 10000, 'daily_search_limit' => 800, 'ai_gen_limit' => 1000, 'max_results_per_query' => 50, 'price' => 39.00],
            ['slug' => 'enterprise', 'name' => 'Enterprise', 'reveal_monthly_credits' => 5000, 'monthly_search_limit' => 50000, 'daily_search_limit' => 2400, 'ai_gen_limit' => 1000, 'max_results_per_query' => 70, 'price' => 79.00],
        ];
        foreach ($plans as $p) {
            $p['is_active'] = true;
            $p['created_at'] = $now;
            $p['updated_at'] = $now;
            SubscriptionPlan::create($p);
        }
    }

    private function plan(string $slug): SubscriptionPlan
    {
        return SubscriptionPlan::where('slug', $slug)->firstOrFail();
    }

    private function userOn(string $slug): User
    {
        $plan = $this->plan($slug);
        return User::create([
            'name' => 'Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'subscription_plan_id' => $plan->id,
        ]);
    }

    private function seedPeople(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Person::create([
                'id' => 'p-' . ($i + 1),
                'first_name' => 'Person' . ($i + 1),
                'last_name' => 'Test',
                'company' => 'Acme Ltd',
            ]);
        }
    }

    private function authHeaders(User $user): array
    {
        return [
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    private function search(User $user, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            '/api/people/search',
            array_merge(['company' => 'Acme', 'allowAdvanceSearch' => false], $overrides),
            $this->authHeaders($user),
        );
    }

    private function addHistory(User $user, int $count, ?\Illuminate\Support\Carbon $createdAt = null): void
    {
        $now = now();
        for ($i = 0; $i < $count; $i++) {
            $ts = $createdAt ?? $now;
            \Illuminate\Support\Facades\DB::table('search_history')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'query' => 'q',
                'filters' => '[]',
                'results_count' => 0,
                'created_at' => $ts,
                'updated_at' => $ts,
            ]);
        }
    }

    // ---- daily limit per plan --------------------------------------------

    public function test_starter_daily_limit_blocks_at_200(): void
    {
        $user = $this->userOn('starter');
        $plan = $this->plan('starter');
        $this->seedPeople(1);

        // Fill exactly to the daily limit (but under monthly) via history rows.
        $this->addHistory($user, $plan->daily_search_limit);

        $this->search($user)
            ->assertStatus(429)
            ->assertJsonPath('code', 'daily_limit_reached')
            ->assertJsonPath('remaining_daily', 0)
            ->assertJsonPath('remaining', $plan->monthly_search_limit - $plan->daily_search_limit);
    }

    public function test_pro_daily_limit_blocks_at_800(): void
    {
        $user = $this->userOn('pro');
        $plan = $this->plan('pro');
        $this->seedPeople(1);

        $this->addHistory($user, $plan->daily_search_limit);

        $this->search($user)->assertStatus(429)->assertJsonPath('code', 'daily_limit_reached');
    }

    public function test_enterprise_daily_limit_blocks_at_2400(): void
    {
        $user = $this->userOn('enterprise');
        $plan = $this->plan('enterprise');
        $this->seedPeople(1);

        $this->addHistory($user, $plan->daily_search_limit);

        $this->search($user)->assertStatus(429)->assertJsonPath('code', 'daily_limit_reached');
    }

    // ---- succeeds below limit ---------------------------------------------

    public function test_search_succeeds_below_daily_limit(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(1);

        $this->search($user)->assertOk()->assertJsonCount(1, 'results');
    }

    // ---- rejected daily search consumes nothing ----------------------------

    public function test_rejected_daily_limit_consumes_no_search(): void
    {
        $user = $this->userOn('starter');
        $plan = $this->plan('starter');
        $this->seedPeople(1);
        $this->addHistory($user, $plan->daily_search_limit);

        $before = SearchHistory::count();
        $this->search($user)->assertStatus(429);
        $this->assertSame($before, SearchHistory::count(), 'Rejected daily-limit search must not consume a search.');
    }

    // ---- monthly limit -----------------------------------------------------

    public function test_monthly_limit_reached_returns_429_and_consumes_nothing(): void
    {
        $user = $this->userOn('starter');
        $plan = $this->plan('starter');
        $this->seedPeople(1);

        // Fill monthly history (>= monthly_search_limit) but keep daily well under cap.
        $this->addHistory($user, $plan->monthly_search_limit);

        $this->search($user)
            ->assertStatus(429)
            ->assertJsonPath('code', 'monthly_limit_reached');

        $this->assertSame($plan->monthly_search_limit, SearchHistory::count(), 'Rejected monthly-limit search must not consume a search.');
    }

    // ---- independence ------------------------------------------------------

    public function test_monthly_and_daily_operate_independently(): void
    {
        $user = $this->userOn('starter');
        $plan = $this->plan('starter');
        $this->seedPeople(1);

        // Fill ONLY the daily cap (starter daily=200 < monthly=1000). The daily gate
        // fires first (daily 429) while monthly still has room — proving the two
        // gates are evaluated independently over the SAME ledger.
        $this->addHistory($user, $plan->daily_search_limit);

        $before = SearchHistory::count();
        $this->search($user)
            ->assertStatus(429)
            ->assertJsonPath('code', 'daily_limit_reached')
            ->assertJsonPath('remaining', $plan->monthly_search_limit - $plan->daily_search_limit);
        $this->assertSame($before, SearchHistory::count(), 'Rejected search must consume nothing.');
    }

    // ---- daily reset -------------------------------------------------------

    public function test_daily_usage_resets_at_day_boundary(): void
    {
        $user = $this->userOn('starter');
        $plan = $this->plan('starter');
        $this->seedPeople(1);

        // History rows created YESTERDAY do not count toward today's daily usage.
        $yesterday = now()->subDay()->startOfDay();
        $this->addHistory($user, $plan->daily_search_limit, $yesterday);

        // Daily remaining is now full again -> search succeeds.
        $this->assertSame($plan->daily_search_limit, $user->remaining_daily_searches, 'Yesterday usage must not count today.');
        $this->search($user)->assertOk();
    }

    // ---- successful search records one row + max_results independent ------

    public function test_successful_search_writes_one_history_row(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(1);

        $before = SearchHistory::count();
        $this->search($user)->assertOk();
        $this->assertSame($before + 1, SearchHistory::count(), 'One executed search = one history row.');
    }

    public function test_max_results_per_query_still_works_with_daily_gate(): void
    {
        $user = $this->userOn('starter'); // max 30
        $this->seedPeople(40);

        $this->search($user)
            ->assertOk()
            ->assertJsonCount(30, 'results')
            ->assertJsonPath('meta.total', 30);
    }
}
