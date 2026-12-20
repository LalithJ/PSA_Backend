<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\ScraperJob;
use App\Models\ScraperJobSubscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Covers GET /api/scraper-jobs (list of the authenticated user's OWN + SUBSCRIBED
 * scraper jobs, compact summaries with SQL-level lead counts, pagination, and
 * owner/subscriber flags). Uses the hand-built in-memory schema pattern so it is
 * independent of the migrated test DB (matching DualCreditSystemTest).
 */
class ScraperJobListTest extends TestCase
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

        Schema::disableForeignKeyConstraints();
        foreach (['scraper_job_subscribers', 'leads', 'scraper_jobs', 'personal_access_tokens', 'users'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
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
            $t->text('error_message')->nullable();
            $t->integer('progress')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->index('job_uuid');
            $t->unique('job_uuid');
            $t->index('user_id');
        });

        Schema::create('leads', function ($t) {
            $t->string('linkedin_url');
            $t->string('job_uuid', 36)->nullable();
            $t->string('status', 50)->nullable()->default('pending');
            $t->primary('linkedin_url');
            $t->index('job_uuid');
        });

        Schema::create('scraper_job_subscribers', function ($t) {
            $t->id();
            $t->string('job_uuid', 36);
            $t->unsignedBigInteger('user_id');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['job_uuid', 'user_id']);
        });
    }

    private function user(): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'secret',
        ]);
    }

    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function makeJob(User $user, array $overrides = []): ScraperJob
    {
        return ScraperJob::create(array_merge([
            'user_id' => $user->id,
            'job_uuid' => (string) Str::uuid(),
            'name' => 'prasanna',
            'title' => null,
            'company' => null,
            'location' => null,
            'search_type' => 'people',
            'status' => 'pending',
            'progress' => 0,
            'search_params' => ['name' => 'prasanna'],
        ], $overrides));
    }

    private function addLead(string $jobUuid, string $status): void
    {
        \Illuminate\Support\Facades\DB::table('leads')->insert([
            'linkedin_url' => 'https://linkedin.com/in/' . uniqid(),
            'job_uuid' => $jobUuid,
            'status' => $status,
        ]);
    }

    public function test_lists_only_owned_and_subscribed_jobs(): void
    {
        $me = $this->user();
        $other = $this->user();

        $mine = $this->makeJob($me, ['name' => 'prasanna']);
        $theirs = $this->makeJob($other, ['name' => 'other']); // not mine, not subscribed
        $shared = $this->makeJob($other, ['name' => 'shared']);
        ScraperJobSubscriber::create(['job_uuid' => $shared->job_uuid, 'user_id' => $me->id]);

        $r = $this->getJson('/api/scraper-jobs', $this->authHeaders($me));

        $r->assertStatus(200);
        $r->assertJsonPath('success', true);
        $uuids = collect($r->json('jobs'))->pluck('job_uuid')->all();
        $this->assertContains($mine->job_uuid, $uuids);
        $this->assertContains($shared->job_uuid, $uuids);
        $this->assertNotContains($theirs->job_uuid, $uuids, 'Non-owner, non-subscriber job must not appear');
    }

    public function test_summary_includes_lead_counts_and_owner_subscribed_flags(): void
    {
        $me = $this->user();
        $other = $this->user();

        $mine = $this->makeJob($me, ['name' => 'prasanna', 'status' => 'completed', 'progress' => 100]);
        $this->addLead($mine->job_uuid, 'promoted');
        $this->addLead($mine->job_uuid, 'promoted');
        $this->addLead($mine->job_uuid, 'failed');

        $shared = $this->makeJob($other, ['name' => 'shared', 'status' => 'processing', 'progress' => 45]);
        $this->addLead($shared->job_uuid, 'enriched');
        ScraperJobSubscriber::create(['job_uuid' => $shared->job_uuid, 'user_id' => $me->id]);

        $r = $this->getJson('/api/scraper-jobs', $this->authHeaders($me));
        $r->assertStatus(200);

        $jobs = collect($r->json('jobs'))->keyBy('job_uuid');

        $mineSummary = $jobs->get($mine->job_uuid);
        $this->assertTrue($mineSummary['is_owner']);
        $this->assertFalse($mineSummary['is_subscribed']);
        $this->assertSame(3, $mineSummary['leads_discovered']);
        $this->assertSame(2, $mineSummary['leads_promoted']);
        $this->assertSame(1, $mineSummary['leads_failed']);
        $this->assertSame('completed', $mineSummary['status']);
        $this->assertSame(100, $mineSummary['progress']);

        $sharedSummary = $jobs->get($shared->job_uuid);
        $this->assertFalse($sharedSummary['is_owner']);
        $this->assertTrue($sharedSummary['is_subscribed']);
        $this->assertSame(1, $sharedSummary['leads_discovered']);
        $this->assertSame(1, $sharedSummary['leads_enriched']);
        $this->assertSame(0, $sharedSummary['leads_promoted']);
        $this->assertSame(0, $sharedSummary['leads_failed']);
    }

    public function test_respects_status_filter_and_pagination_meta(): void
    {
        $me = $this->user();
        $this->makeJob($me, ['status' => 'pending']);
        $this->makeJob($me, ['status' => 'completed']);
        $this->makeJob($me, ['status' => 'completed']);

        $r = $this->getJson('/api/scraper-jobs?status=completed&per_page=1&page=1', $this->authHeaders($me));
        $r->assertStatus(200);
        $r->assertJsonPath('meta.total', 2);
        $r->assertJsonPath('meta.per_page', 1);
        $r->assertJsonPath('meta.last_page', 2);
        $r->assertJsonPath('meta.has_more', true);
        $this->assertCount(1, $r->json('jobs'));
        $this->assertSame('completed', $r->json('jobs.0.status'));

        $r2 = $this->getJson('/api/scraper-jobs?status=active', $this->authHeaders($me));
        $r2->assertStatus(200);
        $this->assertSame(1, $r2->json('meta.total'));
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/scraper-jobs')->assertStatus(401);
    }
}
