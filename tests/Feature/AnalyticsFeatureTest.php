<?php

namespace Tests\Feature;

use App\Models\SearchHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AnalyticsFeatureTest extends TestCase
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

        foreach (['export_requests', 'search_history', 'personal_access_tokens', 'users'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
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

        Schema::create('search_history', function ($t) {
            $t->char('id', 36)->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('query')->nullable();
            $t->json('filters')->nullable();
            $t->integer('results_count')->default(0);
            $t->timestamps();
        });

        Schema::create('export_requests', function ($t) {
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

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Analytics',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
        ]);
    }

    public function test_searches_by_day_bucket_count_follows_requested_range(): void
    {
        $user = $this->makeUser();

        foreach (['7d' => 7, '30d' => 30, '90d' => 90] as $range => $days) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/analytics?range=' . $range)
                ->assertOk()
                ->assertJsonCount($days, 'searchesByDay');
        }
    }

    /**
     * N3: JSON null positions unquote to the string 'null' in MySQL. They (and
     * empty strings) must be excluded in SQL so they neither appear as "null"
     * nor occupy the LIMIT 7 slots.
     */
    public function test_top_positions_excludes_json_null_and_empty_values_before_the_limit(): void
    {
        $user = $this->makeUser();

        // 9 empty-ish buckets that would fill the LIMIT 7 window on their own.
        foreach (array_merge(array_fill(0, 7, null), ['', '']) as $empty) {
            SearchHistory::create([
                'user_id' => $user->id,
                'query' => 'x',
                'filters' => ['position' => $empty],
                'results_count' => 1,
            ]);
        }

        SearchHistory::create([
            'user_id' => $user->id,
            'query' => 'x',
            'filters' => ['position' => 'CEO'],
            'results_count' => 1,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/analytics')
            ->assertOk()
            ->assertJsonCount(7, 'topSearchedPositions')
            ->assertJsonPath('topSearchedPositions.0.position', 'CEO')
            ->assertJsonPath('topSearchedPositions.0.count', 1);

        $positions = collect($response->json('topSearchedPositions'))->pluck('position')->all();
        $this->assertNotContains('null', $positions, 'the literal "null" must never appear');
        $this->assertNotContains('', array_slice($positions, 0, 1), 'empty buckets must not outrank real positions');
        // Remaining 6 slots are the usual padding.
        $this->assertSame(['CEO', '', '', '', '', '', ''], $positions);
    }

    public function test_top_positions_are_aggregated_and_padded(): void
    {
        $user = $this->makeUser();

        foreach (['CTO', 'CTO', 'VP Sales'] as $position) {
            SearchHistory::create([
                'user_id' => $user->id,
                'query' => 'x',
                'filters' => ['position' => $position],
                'results_count' => 1,
            ]);
        }

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/analytics')
            ->assertOk()
            ->assertJsonCount(7, 'topSearchedPositions')
            ->assertJsonPath('topSearchedPositions.0.position', 'CTO')
            ->assertJsonPath('topSearchedPositions.0.count', 2)
            ->assertJsonPath('topSearchedPositions.1.position', 'VP Sales');
    }
}
