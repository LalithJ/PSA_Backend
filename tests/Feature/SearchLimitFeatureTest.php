<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\SearchHistory;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SearchLimitFeatureTest extends TestCase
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

        foreach (['search_history', 'revealed_contacts', 'my_contacts', 'personal_access_tokens', 'people', 'users', 'subscription_plans', 'leads'] as $t) {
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
            $t->string('avatar_url')->nullable();
            $t->string('linkedin_url')->nullable();
            $t->timestamps();
        });

        Schema::create('experience', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('company')->nullable();
            $t->string('position')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->boolean('current')->default(false);
            $t->timestamps();
        });

        Schema::create('education', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('institution')->nullable();
            $t->string('degree')->nullable();
            $t->string('field')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamps();
        });

        Schema::create('social_profiles', function ($t) {
            $t->id();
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

        Schema::create('search_history', function ($t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('query')->nullable();
            $t->json('filters')->nullable();
            $t->integer('results_count')->default(0);
            $t->timestamps();
        });

        Schema::create('revealed_contacts', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('person_id');
            $t->string('type');
            $t->unsignedBigInteger('credit_transaction_id')->nullable();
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

        // Seed the plans.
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
                'id' => 'person-' . ($i + 1),
                'first_name' => 'Person' . ($i + 1),
                'last_name' => 'Test',
                'company' => 'Acme Ltd',
                'position' => 'Marketing',
                'location' => 'Colombo',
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

    public function test_starter_plan_caps_results_to_30(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(40);

        $this->search($user)
            ->assertOk()
            ->assertJsonCount(30, 'results')
            ->assertJsonPath('meta.total', 30);
    }

    public function test_pro_plan_caps_results_to_50(): void
    {
        $user = $this->userOn('pro');
        $this->seedPeople(60);

        $this->search($user)
            ->assertOk()
            ->assertJsonCount(50, 'results')
            ->assertJsonPath('meta.total', 50);
    }

    public function test_enterprise_plan_caps_results_to_70(): void
    {
        $user = $this->userOn('enterprise');
        $this->seedPeople(80);

        $this->search($user)
            ->assertOk()
            ->assertJsonCount(70, 'results')
            ->assertJsonPath('meta.total', 70);
    }

    public function test_returns_all_results_when_fewer_than_cap(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(10);

        $this->search($user)
            ->assertOk()
            ->assertJsonCount(10, 'results')
            ->assertJsonPath('meta.total', 10);
    }

    /**
     * Expiry gate: an expired subscription blocks search, while read-only
     * endpoints (credits, plans) keep working so the SPA can show renewal.
     */
    public function test_expired_subscription_blocks_search_but_not_credits_or_plans(): void
    {
        $user = $this->userOn('starter');
        $user->update(['subscription_expires_at' => now()->subDays(5)]);
        $this->seedPeople(2);

        $this->search($user)
            ->assertStatus(403)
            ->assertJsonPath('code', 'subscription_expired');

        $this->actingAs($user, 'sanctum')->getJson('/api/user/credits')->assertOk();
        $this->actingAs($user, 'sanctum')->getJson('/api/plans')->assertOk();
    }

    /**
     * Grace days from the product config extend access past the expiry date.
     */
    public function test_expired_subscription_respects_grace_days_from_product_config(): void
    {
        $user = $this->userOn('starter');
        $user->update(['subscription_expires_at' => now()->subDay()]);
        $this->seedPeople(2);

        config(['jvzoo.products' => [
            'TEST-STARTER' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => 30, 'grace_days' => 3],
        ]]);

        $this->search($user)->assertOk();
    }

    /**
     * NULL expiry means "no expiry" (legacy accounts) and is never blocked.
     */
    public function test_null_expiry_is_never_blocked(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(2);

        $this->assertNull($user->fresh()->subscription_expires_at);
        $this->search($user)->assertOk();
    }

    /**
     * F1: invalid UTF-8 bytes in name/title must not crash the endpoint.
     * preg_split('/.../u', ...) returns false on invalid UTF-8, and foreach
     * over false raised an ErrorException -> 500.
     */
    public function test_invalid_utf8_search_input_does_not_500(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(2);

        $headers = $this->authHeaders($user);

        // Form-encoded (raw bytes) - the JSON body path would refuse to encode.
        $this->withHeaders($headers)
            ->post('/api/people/search', ['name' => "\xFF\xFE", 'allowAdvanceSearch' => false])
            ->assertOk();

        $this->withHeaders($headers)
            ->post('/api/people/search', ['title' => "\xFF\xFE", 'company' => 'Acme', 'allowAdvanceSearch' => false])
            ->assertOk();
    }

    /**
     * N5: LIKE wildcards in user input must be escaped. Before the fix a
     * search for '%' matched every person locally.
     */
    public function test_wildcard_characters_are_escaped_in_local_search(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(5);

        // S2: wildcard-only filters are rejected outright (no paid external search).
        $this->search($user, ['company' => '', 'name' => '%'])
            ->assertStatus(422)
            ->assertJsonPath('type', 'invalid_search');

        $this->search($user, ['company' => '', 'name' => '_'])
            ->assertStatus(422)
            ->assertJsonPath('type', 'invalid_search');

        // A literal '%' inside a real name still matches.
        Person::create([
            'id' => 'person-percent',
            'first_name' => '100%',
            'last_name' => 'Real',
            'company' => 'Acme Ltd',
        ]);

        $this->search($user, ['company' => '', 'name' => '100%'])
            ->assertOk()
            ->assertJsonPath('type', 'local_search')
            ->assertJsonCount(1, 'results');
    }

    /**
     * N5: repeated spaces must not create empty LIKE terms (LIKE '%%').
     */
    public function test_multiple_spaces_in_name_do_not_produce_empty_terms(): void
    {
        $user = $this->userOn('starter');
        $this->seedPeople(3);

        $this->search($user, ['company' => '', 'name' => 'Person1  Test'])
            ->assertOk()
            ->assertJsonPath('type', 'local_search')
            ->assertJsonCount(1, 'results');
    }

    public function test_uk_location_alias_matches_country_without_matching_city_substrings(): void
    {
        $user = $this->userOn('starter');

        Person::create([
            'id' => 'person-in-uk',
            'first_name' => 'Leicester',
            'last_name' => 'Resident',
            'company' => 'Acme Ltd',
            'position' => 'Engineer',
            'location' => 'Leicester, England, United Kingdom',
            'country_code' => 'GB',
        ]);

        Person::create([
            'id' => 'person-in-milwaukee',
            'first_name' => 'Milwaukee',
            'last_name' => 'Resident',
            'company' => 'Acme Ltd',
            'position' => 'Engineer',
            'location' => 'Milwaukee, Wisconsin, United States',
            'country_code' => 'US',
        ]);

        $this->search($user, ['company' => '', 'location' => 'uk'])
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', 'person-in-uk');

        $this->search($user, ['company' => '', 'location' => 'United Kingdom'])
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', 'person-in-uk');

        $this->search($user, ['company' => '', 'location' => 'GB'])
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', 'person-in-uk');
    }

    public function test_title_search_requires_each_keyword_without_requiring_a_phrase_match(): void
    {
        $user = $this->userOn('starter');

        foreach ([
            ['person-title-forward', 'Full Stack Microsoft 365 Developer'],
            ['person-title-reversed', 'Developer for Microsoft platforms'],
            ['person-title-missing-word', 'Microsoft cloud consultant'],
        ] as [$id, $position]) {
            Person::create([
                'id' => $id,
                'first_name' => 'Title',
                'last_name' => 'Search',
                'company' => 'Acme Ltd',
                'position' => $position,
                'location' => 'Colombo',
            ]);
        }

        $this->search($user, ['title' => 'Microsoft developer'])
            ->assertOk()
            ->assertJsonCount(2, 'results')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_short_codes_match_both_country_and_us_state_interpretations(): void
    {
        $user = $this->userOn('starter');

        foreach ([
            ['person-in-india', 'Mumbai, India', 'IN'],
            ['person-in-indiana', 'Indianapolis, Indiana, United States', 'US'],
            ['person-de-germany', 'Berlin, Germany', 'DE'],
            ['person-de-delaware', 'Wilmington, Delaware, United States', 'US'],
        ] as [$id, $location, $countryCode]) {
            Person::create([
                'id' => $id,
                'first_name' => 'Location',
                'last_name' => 'Test',
                'company' => 'Acme Ltd',
                'position' => 'Engineer',
                'location' => $location,
                'country_code' => $countryCode,
            ]);
        }

        // 'in' must match India AND Indiana (state table must not shadow the country).
        $this->search($user, ['company' => '', 'location' => 'in'])
            ->assertOk()
            ->assertJsonCount(2, 'results');

        // 'de' must match Germany AND Delaware.
        $this->search($user, ['company' => '', 'location' => 'de'])
            ->assertOk()
            ->assertJsonCount(2, 'results');
    }

    // ---- S3: US aliases + country_code matching -----------------------------

    public function test_usa_and_united_states_match_each_other_and_country_code(): void
    {
        $user = $this->userOn('starter');

        Person::create([
            'id' => 'person-us-austin',
            'first_name' => 'Austin',
            'last_name' => 'Resident',
            'company' => 'Acme Ltd',
            'position' => 'Engineer',
            'location' => 'Austin, TX, US',
            'country_code' => 'US',
        ]);

        foreach (['usa', 'united states', 'us', 'United States of America'] as $q) {
            $this->search($user, ['company' => '', 'location' => $q])
                ->assertOk()
                ->assertJsonCount(1, 'results')
                ->assertJsonPath('results.0.id', 'person-us-austin');
        }
    }

    public function test_india_and_in_match_country_code(): void
    {
        $user = $this->userOn('starter');

        Person::create([
            'id' => 'person-in-mumbai',
            'first_name' => 'Mumbai',
            'last_name' => 'Resident',
            'company' => 'Acme Ltd',
            'position' => 'Engineer',
            'location' => 'Mumbai',
            'country_code' => 'IN',
        ]);

        foreach (['india', 'in', 'IN'] as $q) {
            $this->search($user, ['company' => '', 'location' => $q])
                ->assertOk()
                ->assertJsonCount(1, 'results')
                ->assertJsonPath('results.0.id', 'person-in-mumbai');
        }
    }

    // ---- S6: deterministic ordering ----------------------------------------

    public function test_local_search_is_deterministic_ordered_by_id(): void
    {
        $user = $this->userOn('starter');

        foreach (['p-c', 'p-a', 'p-b'] as $id) {
            Person::create([
                'id' => $id,
                'first_name' => 'Same',
                'last_name' => 'Second',
                'company' => 'Acme Ltd',
                'position' => 'Engineer',
                'location' => 'Colombo',
            ]);
        }

        $response = $this->search($user)->assertOk();
        $ids = array_column($response->json('results'), 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids, 'results must be ordered deterministically by id');
    }

    // ---- S10: filter length validation -------------------------------------

    public function test_filters_longer_than_255_characters_are_rejected(): void
    {
        $user = $this->userOn('starter');
        $tooLong = str_repeat('a', 256);

        foreach (['name', 'company', 'title', 'location'] as $field) {
            $this->search($user, [$field => $tooLong, 'company' => $field === 'company' ? $tooLong : 'Acme'])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }
    }

    // ---- S1: multibyte-safe weak-title check -------------------------------

    public function test_multibyte_weak_title_is_treated_as_weak(): void
    {
        $user = $this->userOn('starter');

        // 3 multibyte chars = 6 bytes: strlen() would call it strong (>=4).
        $this->search($user, ['company' => '', 'name' => '', 'title' => 'ééé', 'location' => ''])
            ->assertStatus(422)
            ->assertJsonPath('type', 'invalid_search');
    }

    // ---- S2: wildcard-only filters -----------------------------------------

    public function test_wildcard_only_filters_are_rejected(): void
    {
        $user = $this->userOn('starter');

        foreach (['%%%', '___', ' % _ '] as $wild) {
            $this->search($user, ['company' => $wild, 'allowAdvanceSearch' => true])
                ->assertStatus(422)
                ->assertJsonPath('type', 'invalid_search');
        }
    }

    public function test_no_route_points_at_a_raw_contact_method(): void
    {
        $routes = collect(app('router')->getRoutes())->map(fn ($r) => $r->getActionName())->all();

        foreach ($routes as $action) {
            $this->assertStringNotContainsString('checkEmailStatus', (string) $action);
        }

        $controller = \App\Http\Controllers\Api\PeopleController::class;
        $this->assertFalse(method_exists($controller, 'checkEmailStatus'));
        $this->assertFalse(method_exists($controller, 'unifyResult'));
        $this->assertFalse(method_exists($controller, 'transformPerson'));
        $this->assertFalse(method_exists($controller, 'maskString'));

        // No ungated raw contact assignment left in the controller.
        $src = file_get_contents(base_path('app/Http/Controllers/Api/PeopleController.php'));
        $this->assertStringNotContainsString("'email' => \$data->email", $src);
        $this->assertStringNotContainsString("'email' => \$person->email,", $src);
        $this->assertStringNotContainsString("'phone' => \$person->phone,", $src);
    }

    public function test_unrevealed_email_and_phone_are_null_in_search_show_and_my_contacts(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('my_contacts')) {
            \Illuminate\Support\Facades\Schema::create('my_contacts', function ($t) {
                $t->uuid('id')->primary();
                $t->unsignedBigInteger('user_id');
                $t->string('person_id');
                $t->string('source')->default('manual');
                $t->boolean('is_revealed')->default(false);
                $t->timestamp('revealed_at')->nullable();
                $t->timestamps();
            });
        }

        $user = $this->userOn('starter');

        // The DB holds real values; the user has revealed nothing.
        $person = Person::create([
            'id' => 'person-secret',
            'first_name' => 'Secret',
            'last_name' => 'Person',
            'company' => 'Acme Ltd',
            'position' => 'Marketing',
            'location' => 'Colombo',
            'email' => 'secret@example.com',
            'phone' => '+1 555 0000',
        ]);

        \App\Models\MyContact::create([
            'user_id' => $user->id,
            'person_id' => $person->id,
            'source' => 'manual',
        ]);

        $headers = $this->authHeaders($user);

        // search
        $res = $this->postJson('/api/people/search', ['company' => 'Acme', 'allowAdvanceSearch' => false], $headers)->assertOk();
        $this->assertNull($res->json('results.0.person.email'), 'search must not leak an unrevealed email');
        $this->assertNull($res->json('results.0.person.phone'), 'search must not leak an unrevealed phone');

        // show
        $show = $this->getJson('/api/people/' . $person->id, $headers)->assertOk();
        $this->assertNull($show->json('person.email'));
        $this->assertNull($show->json('person.phone'));

        // my-contacts
        $contacts = $this->getJson('/api/my-contacts', $headers)->assertOk();
        $this->assertNull($contacts->json('contacts.0.person.email'));
        $this->assertNull($contacts->json('contacts.0.person.phone'));

        // The database still holds the values (they are gated, never masked).
        $this->assertSame('secret@example.com', $person->fresh()->email);
        $this->assertSame('+1 555 0000', $person->fresh()->phone);
    }

    /**
     * Item t.5: analytics reads the key search_history actually stores. The
     * search below writes search_history via PeopleController itself.
     */
    public function test_analytics_reads_the_title_written_by_people_controller(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('export_requests')) {
            \Illuminate\Support\Facades\Schema::create('export_requests', function ($t) {
                $t->char('id', 36)->primary();
                $t->unsignedBigInteger('user_id');
                $t->char('search_id', 36)->nullable();
                $t->string('format')->default('csv');
                $t->string('status')->default('completed');
                $t->string('download_url')->nullable();
                $t->string('file_path')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->timestamps();
            });
        }

        $user = $this->userOn('starter');
        $this->seedPeople(1);

        // PeopleController::search writes filters = {name, company, title, ...}.
        $this->search($user, ['company' => '', 'title' => 'Marketing', 'allowAdvanceSearch' => false])
            ->assertOk()
            ->assertJsonPath('type', 'local_search');

        $this->assertDatabaseHas('search_history', ['user_id' => $user->id]);

        $response = $this->getJson('/api/analytics?range=7d', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(7, 'searchesByDay')
            ->assertJsonPath('topSearchedPositions.0.position', 'Marketing')
            ->assertJsonPath('topSearchedPositions.0.count', 1);

        // Day buckets are ascending and today's bucket carries the search.
        $days = $response->json('searchesByDay');
        $dates = array_column($days, 'date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates, 'searchesByDay must stay ordered by date');
        $this->assertSame(now()->format('Y-m-d'), end($dates));
        $this->assertSame(1, (int) end($days)['count']);
    }
}