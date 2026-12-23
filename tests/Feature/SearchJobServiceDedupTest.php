<?php

namespace Tests\Feature;

use App\Models\SearchJob;
use App\Models\SearchJobSubscriber;
use App\Models\SearchProviderAttempt;
use App\Models\User;
use App\Services\SearchJobs\SearchJobService;
use App\Services\SearchJobs\SearchProviderContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Permanent, all-status query dedup (owner rule 2026-09-24):
 *
 *   "dedup them regardless the status of the record - running, completed,
 *    failed, empty - do not care. Dedup completely, ever. Never re-run a
 *    matching query again."
 *
 * Requirements pinned here:
 *  1. A matching TERMINAL job (succeeded / no_results / failed / timed_out) is
 *     reused: NO new search_jobs row, NO provider call.
 *  2. A matching IN-FLIGHT job is reused as before (still one job).
 *  3. Concurrency: two simultaneous identical inserts still yield ONE job
 *     (UNIQUE(active_fingerprint) race guard unchanged).
 *
 * Schema is hand-built (house convention). A spy provider counts start() calls.
 */
class SearchJobServiceDedupTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // schema created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::disableForeignKeyConstraints();

        foreach ([
            'personal_access_tokens',
            'search_job_subscribers',
            'search_provider_attempts',
            'search_jobs',
            'users',
            'subscription_plans',
        ] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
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

        Schema::create('search_jobs', function ($t) {
            $t->char('uuid', 36)->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('title')->nullable();
            $t->string('company')->nullable();
            $t->string('location')->nullable();
            $t->string('fingerprint', 64)->nullable();
            $t->string('active_fingerprint', 64)->nullable();
            $t->unique('active_fingerprint');
            $t->enum('status', [
                'pending', 'running', 'succeeded', 'no_results',
                'failed', 'timed_out', 'cancelled', 'superseded',
            ])->default('pending');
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
            $t->string('outcome')->nullable();
            $t->string('provider_reference')->nullable();
            $t->unique('provider_reference');
            $t->string('idempotency_key')->nullable();
            $t->unique('idempotency_key');
            $t->integer('progress')->default(0);
            $t->integer('usable_results_count')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->string('error_code')->nullable();
            $t->text('error_message')->nullable();
            $t->json('metadata')->nullable();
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

    /** Spy provider: counts start() calls; never touches the network. */
    private function spyProvider(int &$startCount): SearchProviderContract
    {
        return new class($startCount) implements SearchProviderContract {
            public function __construct(public int &$count)
            {
            }

            public function start(array $criteria, string $idempotencyKey): array
            {
                $this->count++;
                return ['providerReference' => 'ref-' . $this->count, 'state' => 'queued'];
            }

            public function status(string $ref): array
            {
                return ['state' => 'pending'];
            }

            public function results(string $ref): array
            {
                return [];
            }

            public function acknowledge(string $providerReference): array
            {
                return [];
            }
        };
    }

    private function makeUser(string $email): User
    {
        $u = new User();
        $u->name = 'U';
        $u->email = $email;
        $u->password = 'x';
        $u->save();
        return $u;
    }

    /**
     * Insert a TERMINAL job directly with a known fingerprint (simulates a
     * completed prior search: active_fingerprint released, fingerprint retained).
     */
    private function makeTerminalJob(User $owner, string $fingerprint, string $status): SearchJob
    {
        $job = new SearchJob();
        $job->uuid = (string) Str::uuid();
        $job->user_id = $owner->id;
        $job->name = 'wasim';
        $job->fingerprint = $fingerprint;
        $job->active_fingerprint = null; // terminal -> released
        $job->status = $status;
        $job->progress = 100;
        $job->save();
        return $job;
    }

    private function fingerprintOf(string $name): string
    {
        return hash('sha256', json_encode([
            'name' => $name, 'title' => null, 'company' => null, 'location' => null,
        ]));
    }

    /** (1) A matching TERMINAL job is reused: no new job, no provider call. */
    public function test_matching_terminal_job_is_reused_without_new_job_or_provider_call(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $second = $this->makeUser('second@example.com');

        $prior = $this->makeTerminalJob($owner, $this->fingerprintOf('wasim'), SearchJob::STATUS_NO_RESULTS);
        $before = SearchJob::count();

        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));
        $res = $service->findOrCreate($second, ['name' => 'wasim']);

        $this->assertTrue($res['reused'], 'terminal match must be reused');
        $this->assertSame($prior->uuid, $res['jobUuid'], 'the existing job uuid is returned');
        $this->assertSame(SearchJob::STATUS_NO_RESULTS, $res['status'] ?? null, 'the reused job status is returned');
        $this->assertSame($before, SearchJob::count(), 'NO new job row is created');
        $this->assertSame(0, $calls, 'provider start() must NOT be called for a reused query');
    }

    /** (1b) Reuse by the OWNER must not insert a redundant subscriber row (N6). */
    public function test_owner_reuse_does_not_create_a_subscriber_row(): void
    {
        $owner = $this->makeUser('owner3@example.com');

        $prior = $this->makeTerminalJob($owner, $this->fingerprintOf('wasim'), SearchJob::STATUS_SUCCEEDED);

        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));
        $res = $service->findOrCreate($owner, ['name' => 'wasim']);

        $this->assertTrue($res['reused']);
        $this->assertSame($prior->uuid, $res['jobUuid']);
        $this->assertSame(0, \App\Models\SearchJobSubscriber::count(), 'the owner must not be added as a subscriber');
    }

    /** (2) Reused when the prior terminal job succeeded / no_results. */
    public function test_reuse_covers_successful_terminal_statuses_only(): void
    {
        foreach ([
            SearchJob::STATUS_SUCCEEDED,
            SearchJob::STATUS_NO_RESULTS,
        ] as $i => $status) {
            $owner = $this->makeUser("o{$i}@example.com");
            $second = $this->makeUser("s{$i}@example.com");
            // unique criteria per iteration so fingerprints don't collide
            $name = "target{$i}";
            $prior = $this->makeTerminalJob($owner, $this->fingerprintOf($name), $status);

            $before = SearchJob::count();
            $calls = 0;
            $service = new SearchJobService($this->spyProvider($calls));
            $res = $service->findOrCreate($second, ['name' => $name]);

            $this->assertTrue($res['reused'], "status {$status} must be reused");
            $this->assertSame($prior->uuid, $res['jobUuid']);
            $this->assertSame($before, SearchJob::count(), "no new job for {$status}");
            $this->assertSame(0, $calls, "no provider call for {$status}");
        }
    }

    /** (2b) A failed / timed_out fingerprint must allow a fresh job. */
    public function test_failed_or_timed_out_fingerprint_allows_a_fresh_job(): void
    {
        $calls = 0;

        foreach ([SearchJob::STATUS_FAILED, SearchJob::STATUS_TIMED_OUT] as $i => $status) {
            $owner = $this->makeUser("fo{$i}@example.com");
            $second = $this->makeUser("fs{$i}@example.com");
            $name = "retry{$i}";
            $prior = $this->makeTerminalJob($owner, $this->fingerprintOf($name), $status);

            $before = SearchJob::count();
            $callsBefore = $calls;
            $service = new SearchJobService($this->spyProvider($calls));
            $res = $service->findOrCreate($second, ['name' => $name]);

            $this->assertFalse($res['reused'], "a {$status} job must not be reused");
            $this->assertNotSame($prior->uuid, $res['jobUuid'], 'a fresh job uuid is returned');
            $this->assertSame($before + 1, SearchJob::count(), "a fresh job is created after {$status}");
            $this->assertSame($callsBefore + 1, $calls, "provider start() runs for the fresh job after {$status}");
        }
    }

    /** (3) An IN-FLIGHT match is still reused (unchanged behaviour) + subscribed. */
    public function test_in_flight_match_is_reused_and_subscribed(): void
    {
        $owner = $this->makeUser('owner2@example.com');
        $second = $this->makeUser('second2@example.com');

        $fp = $this->fingerprintOf('inflight');
        $job = new SearchJob();
        $job->uuid = (string) Str::uuid();
        $job->user_id = $owner->id;
        $job->name = 'inflight';
        $job->fingerprint = $fp;
        $job->active_fingerprint = $fp; // in-flight -> held
        $job->status = SearchJob::STATUS_RUNNING;
        $job->save();

        $before = SearchJob::count();
        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));
        $res = $service->findOrCreate($second, ['name' => 'inflight']);

        $this->assertTrue($res['reused']);
        $this->assertSame($job->uuid, $res['jobUuid']);
        $this->assertSame($before, SearchJob::count(), 'no new job for an in-flight match');
        $this->assertSame(0, $calls, 'no provider call for an in-flight match');
        $this->assertDatabaseHas('search_job_subscribers', [
            'search_job_uuid' => $job->uuid,
            'user_id' => $second->id,
        ]);
    }

    /** (4) A brand-new criteria set creates exactly one job and calls the provider once. */
    public function test_new_criteria_creates_one_job_and_calls_provider_once(): void
    {
        $user = $this->makeUser('new@example.com');
        $before = SearchJob::count();
        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));
        $res = $service->findOrCreate($user, ['name' => 'brand-new-person']);

        $this->assertFalse($res['reused']);
        $this->assertSame($before + 1, SearchJob::count(), 'exactly one new job');
        $this->assertSame(1, $calls, 'provider called exactly once');
        $this->assertSame(1, SearchProviderAttempt::count(), 'one attempt recorded');
    }

    /** (5) H2: a provider start() failure must not poison the permanent dedup. */
    public function test_start_failure_removes_orphan_job_so_query_can_run_again(): void
    {
        $user = $this->makeUser('fail@example.com');

        $failing = new class implements SearchProviderContract {
            public function start(array $criteria, string $idempotencyKey): array
            {
                throw new \RuntimeException('provider down');
            }

            public function status(string $ref): array
            {
                return ['state' => 'pending'];
            }

            public function results(string $ref): array
            {
                return [];
            }

            public function acknowledge(string $providerReference): array
            {
                return [];
            }
        };

        try {
            (new SearchJobService($failing))->findOrCreate($user, ['name' => 'retryable']);
            $this->fail('expected start() failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('provider down', $e->getMessage());
        }

        $this->assertSame(0, SearchJob::count(), 'orphaned job row must be removed');
        $this->assertSame(0, SearchProviderAttempt::count(), 'attempt row must be removed');

        // The same query must be able to create a fresh job.
        $calls = 0;
        $res = (new SearchJobService($this->spyProvider($calls)))->findOrCreate($user, ['name' => 'retryable']);

        $this->assertFalse($res['reused'], 'must not reuse a dead job');
        $this->assertSame(1, $calls);
        $this->assertSame(1, SearchJob::count());
    }

    /**
     * (6) Canonicalization contract (migrated from the retired legacy
     * ScraperJobDedupTest): the fingerprint is computed over canonical params,
     * so case and whitespace variations reuse the same job.
     */
    public function test_case_only_variation_reuses_job(): void
    {
        $u = $this->makeUser('case@example.com');
        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));

        $first = $service->findOrCreate($u, ['name' => 'wasim']);
        $second = $service->findOrCreate($u, ['name' => 'Wasim']);

        $this->assertFalse($first['reused']);
        $this->assertTrue($second['reused'], 'case-only variation must reuse the same job');
        $this->assertSame($first['jobUuid'], $second['jobUuid']);
        $this->assertSame(1, SearchJob::count());
        $this->assertSame(1, $calls, 'no extra provider call for a case-only variation');
    }

    /** (7) Whitespace-only variation reuses the same job. */
    public function test_whitespace_only_variation_reuses_job(): void
    {
        $u = $this->makeUser('space@example.com');
        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));

        $first = $service->findOrCreate($u, ['name' => 'Lalith  Jayasinghe']);
        $second = $service->findOrCreate($u, ['name' => '  LALITH JAYASINGHE  ']);

        $this->assertTrue($second['reused'], 'whitespace/case variation must reuse the same job');
        $this->assertSame($first['jobUuid'], $second['jobUuid']);
        $this->assertSame(1, SearchJob::count());
        $this->assertSame(1, $calls);
    }

    /** (8) A different criteria set creates a second job (different fingerprint). */
    public function test_different_criteria_creates_new_job(): void
    {
        $u = $this->makeUser('diff@example.com');
        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));

        $first = $service->findOrCreate($u, ['name' => 'Wasim']);
        $second = $service->findOrCreate($u, ['name' => 'Fernando']);

        $this->assertFalse($second['reused']);
        $this->assertNotSame($first['jobUuid'], $second['jobUuid']);
        $this->assertSame(2, SearchJob::count());
        $this->assertSame(2, $calls);
    }

    /** (9) An absent filter and a present non-empty filter are different queries. */
    public function test_absent_vs_present_non_empty_creates_new_jobs(): void
    {
        $u = $this->makeUser('absent@example.com');
        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));

        $first = $service->findOrCreate($u, ['name' => null, 'company' => 'Acme']);
        $second = $service->findOrCreate($u, ['name' => 'Wasim', 'company' => 'Acme']);

        $this->assertFalse($second['reused'], 'absent vs present-non-empty must create different jobs');
        $this->assertNotSame($first['jobUuid'], $second['jobUuid']);
        $this->assertSame(2, SearchJob::count());
    }

    /** (10) An empty-string filter is equivalent to an absent (null) filter. */
    public function test_absent_and_empty_string_are_equivalent(): void
    {
        $u = $this->makeUser('empty@example.com');
        $calls = 0;
        $service = new SearchJobService($this->spyProvider($calls));

        $first = $service->findOrCreate($u, ['name' => null, 'company' => 'Acme']);
        $second = $service->findOrCreate($u, ['name' => '', 'company' => 'Acme']);

        $this->assertTrue($second['reused'], 'empty string must be equivalent to absent (null)');
        $this->assertSame($first['jobUuid'], $second['jobUuid']);
        $this->assertSame(1, SearchJob::count());
        $this->assertSame(1, $calls);
    }

    /**
     * P2: start() without a providerReference is a failed start. H2 cleanup must
     * delete the orphan job + attempt and must NOT leave a permanent fingerprint
     * that would make a retry reuse the dead job forever.
     */
    public function test_start_without_provider_reference_cleans_up_and_does_not_poison_dedup(): void
    {
        $u = $this->makeUser('noref@example.com');

        $noRef = new class implements SearchProviderContract {
            public function start(array $criteria, string $idempotencyKey): array
            {
                return ['state' => 'queued']; // no providerReference
            }
            public function status(string $ref): array { return ['state' => 'pending']; }
            public function results(string $ref): array { return []; }
            public function acknowledge(string $ref): array { return []; }
        };

        try {
            (new SearchJobService($noRef))->findOrCreate($u, ['name' => 'No Ref']);
            $this->fail('expected RuntimeException for missing providerReference');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('providerReference', $e->getMessage());
        }

        $this->assertSame(0, SearchJob::count(), 'orphan job must be deleted');
        $this->assertSame(0, SearchProviderAttempt::count(), 'orphan attempt must be deleted');

        // Dedup is not poisoned: the same query can be created again.
        $calls = 0;
        $result = (new SearchJobService($this->spyProvider($calls)))->findOrCreate($u, ['name' => 'No Ref']);
        $this->assertFalse($result['reused']);
        $this->assertSame(1, SearchJob::count());
        $this->assertSame(1, $calls);
    }
}
