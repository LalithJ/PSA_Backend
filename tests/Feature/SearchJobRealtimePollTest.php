<?php

namespace Tests\Feature;

use App\Models\SearchJob;
use App\Models\SearchProviderAttempt;
use App\Models\Person;
use App\Models\User;
use App\Services\PromotedDataImporter;
use App\Services\SearchJobs\SearchJobRunner;
use App\Services\SearchJobs\ProviderJobNotFoundException;
use App\Services\SearchJobs\ProviderResultsNotReadyException;
use App\Services\SearchJobs\SearchProviderContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SearchJobRunner real-time behavior (L4 targeted fix):
 *
 * The runner is the unit the 3s poll hits (via SearchJobController::show ->
 * finalizeIfReady) and the 1-minute reconciler both call. Requirements:
 *  1. A non-terminal job poll returns FRESH live progress (runs provider status).
 *  2. The moment the provider reports native "completed", the job is promoted
 *     (importer) + marked succeeded + active_fingerprint released in the SAME
 *     call — no waiting for the next reconciler tick.
 *  3. Overlap-safe: when a racing poll + reconciler both observe "completed",
 *     exactly ONE wins the import; the loser no-ops (importer called once).
 *
 * Schema is hand-built (house convention) so no migration/collision with the
 * shared test DB. Fakes are injected for provider + importer to isolate logic.
 */
class SearchJobRealtimePollTest extends TestCase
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
            'people',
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

        Schema::create('people', function ($t) {
            $t->string('id')->primary();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('linkedin_url')->nullable();
            $t->timestamps();
        });
    }

    private function makeJob(User $user, string $status = SearchJob::STATUS_RUNNING, int $progress = 40): SearchJob
    {
        $job = new SearchJob();
        $job->uuid = (string) Str::uuid();
        $job->user_id = $user->id;
        $job->name = 'Wasim';
        $job->active_fingerprint = hash('sha256', 'a'.(string) Str::uuid());
        $job->status = $status;
        $job->progress = $progress;
        $job->save();

        $attempt = new SearchProviderAttempt();
        $attempt->search_job_uuid = $job->uuid;
        $attempt->provider = 'own_api';
        $attempt->sequence = 1;
        $attempt->status = 'running';
        $attempt->idempotency_key = (string) Str::uuid();
        $attempt->provider_reference = 'ref-'.substr($job->uuid, 0, 8);
        $attempt->save();

        $job->update(['current_attempt_id' => $attempt->id]);

        return $job->fresh();
    }

    /** Fake provider: scripted native states by reference. */
    private function fakeProvider(array $script): SearchProviderContract
    {
        return new class($script) implements SearchProviderContract {
            public function __construct(public array $script)
            {
            }

            public function start(array $criteria, string $idempotencyKey): array
            {
                return ['providerReference' => 'x', 'state' => 'queued'];
            }

            public function status(string $ref): array
            {
                $s = $this->script['status'] ?? [];
                return [
                    'state' => $s['state'] ?? 'pending',
                    'progress' => $s['progress'] ?? 0,
                ];
            }

            public function results(string $ref): array
            {
                return $this->script['results'] ?? [];
            }

            public function acknowledge(string $ref): array
            {
                return ['reference' => $ref, 'acknowledged' => true];
            }
        };
    }

    /** Counting fake importer via Mockery. */
    private function fakeImporter(int &$calls): PromotedDataImporter
    {
        $importer = \Mockery::mock(PromotedDataImporter::class);
        $importer->shouldReceive('importResults')
            ->andReturnUsing(function (array $records) use (&$calls) {
                $calls++;
                return count($records);
            });
        return $importer;
    }

    private function user(): User
    {
        return User::create([
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('password'),
            'name' => 'Test User',
        ]);
    }

    public function test_pending_job_syncs_live_progress(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 10);
        $ref = $job->attempts()->first()->provider_reference;

        $provider = $this->fakeProvider(['status' => ['state' => 'processing', 'progress' => 66]]);
        $importerCalls = 0;
        $importer = $this->fakeImporter($importerCalls);
        $runner = new SearchJobRunner($provider, $importer);

        $out = $runner->runJob($job->uuid);

        $job->refresh();
        $this->assertSame(SearchJob::STATUS_RUNNING, $job->status);
        $this->assertSame(66, (int) $job->progress);
        $this->assertSame(0, $importerCalls);
        $this->assertArrayNotHasKey('already', $out);
    }

    public function test_results_409_then_200_keeps_the_job_running_then_succeeds(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);
        $fingerprint = $job->active_fingerprint;

        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->andReturn(['state' => 'completed', 'progress' => 100]);
        $provider->shouldReceive('results')->once()
            ->andThrow(new ProviderResultsNotReadyException('409 not_ready'));
        $provider->shouldReceive('results')->once()
            ->andReturn([['promoted_data' => ['people' => ['id' => 'p1', 'first_name' => 'A', 'last_name' => 'B']]]]);
        $provider->shouldReceive('acknowledge')->andReturn([]);

        $calls = 0;
        $runner = new SearchJobRunner($provider, $this->fakeImporter($calls));

        // First tick: 409 not_ready -> still running, fingerprint intact, not no_results.
        $out = $runner->runJob($job->uuid);
        $fresh = SearchJob::query()->where('uuid', $job->uuid)->firstOrFail();
        $this->assertSame(SearchJob::STATUS_RUNNING, $fresh->status);
        $this->assertSame($fingerprint, $fresh->active_fingerprint, 'fingerprint must stay held while running');
        $this->assertNull($fresh->completed_at);
        $this->assertSame('results_not_ready', $out['note'] ?? null);
        $this->assertSame(0, $calls, 'nothing imported on 409');

        // Second tick: 200 -> imported, succeeded, fingerprint released.
        $out2 = $runner->runJob($job->uuid);
        $fresh->refresh();
        $this->assertSame(SearchJob::STATUS_SUCCEEDED, $fresh->status);
        $this->assertNull($fresh->active_fingerprint);
        $this->assertSame(1, $calls);
        $this->assertSame(SearchJob::STATUS_SUCCEEDED, $out2['status']);
    }

    public function test_transient_provider_error_keeps_job_running_and_fingerprint_intact(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);
        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->once()
            ->andThrow(new \RuntimeException('status failed: 500'));
        $calls = 0;

        $out = (new SearchJobRunner($provider, $this->fakeImporter($calls)))->runJob($job->uuid);
        $fresh = SearchJob::query()->where('uuid', $job->uuid)->firstOrFail();

        $this->assertSame(SearchJob::STATUS_RUNNING, $fresh->status);
        $this->assertNotNull($fresh->active_fingerprint);
        $this->assertNull($fresh->completed_at);
        $this->assertSame('provider_unavailable', $out['note'] ?? null);
    }

    public function test_missing_provider_job_fails_and_releases_fingerprint_in_database(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);
        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->once()
            ->andThrow(new ProviderJobNotFoundException('ref-dead'));
        $calls = 0;

        (new SearchJobRunner($provider, $this->fakeImporter($calls)))->runJob($job->uuid);
        $fresh = SearchJob::query()->where('uuid', $job->uuid)->firstOrFail();

        $this->assertSame(SearchJob::STATUS_FAILED, $fresh->status);
        $this->assertNull($fresh->active_fingerprint);
        $this->assertNotNull($fresh->completed_at);

        // The provider attempt must not stay 'running' after a 404 status.
        $attempt = SearchProviderAttempt::where('search_job_uuid', $job->uuid)->firstOrFail();
        $this->assertSame('failed', $attempt->status);
        $this->assertSame('failed', $attempt->outcome);
        $this->assertNotNull($attempt->completed_at);
        $this->assertStringContainsString('Provider job not found', (string) $attempt->error_message);
    }

    public function test_results_404_after_completed_fails_and_releases_fingerprint(): void
    {
        // The job reported `completed` on status, but /results 404s (vanished between
        // the two calls). This is TERMINAL - not a transient that keeps the job running.
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);
        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->once()
            ->andReturn(['state' => 'completed', 'progress' => 100]);
        $provider->shouldReceive('results')->once()
            ->andThrow(new ProviderJobNotFoundException('ref-dead'));
        $calls = 0;

        (new SearchJobRunner($provider, $this->fakeImporter($calls)))->runJob($job->uuid);
        $fresh = SearchJob::query()->where('uuid', $job->uuid)->firstOrFail();

        $this->assertSame(SearchJob::STATUS_FAILED, $fresh->status);
        $this->assertNull($fresh->active_fingerprint);
        $this->assertNotNull($fresh->completed_at);
        $this->assertSame(0, $calls, 'importer must not run when results 404s');

        // The provider attempt must be closed out by finalizeFailure() too.
        $attempt = SearchProviderAttempt::where('search_job_uuid', $job->uuid)->firstOrFail();
        $this->assertSame('failed', $attempt->status);
        $this->assertSame('failed', $attempt->outcome);
        $this->assertNotNull($attempt->completed_at);
        $this->assertStringContainsString('Provider job not found', (string) $attempt->error_message);
    }

    /**
     * N11: attempts() is ordered by sequence ASC, so the newest attempt must be
     * picked explicitly (sortByDesc('sequence')), not attempts->first().
     */
    public function test_show_reports_the_latest_attempt_by_sequence(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);

        $second = new SearchProviderAttempt();
        $second->search_job_uuid = $job->uuid;
        $second->provider = 'prospeo';
        $second->sequence = 2;
        $second->status = 'running';
        $second->idempotency_key = (string) Str::uuid();
        $second->provider_reference = 'ref-second';
        $second->save();

        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->andReturn(['state' => 'pending', 'progress' => 40]);
        $calls = 0;
        $this->app->instance(SearchJobRunner::class, new SearchJobRunner($provider, $this->fakeImporter($calls)));

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/search-jobs/{$job->uuid}")
            ->assertOk()
            ->assertJsonPath('providerReference', 'ref-second');
    }

    /**
     * F5: the runner must poll the LATEST attempt (highest sequence), not the
     * oldest one (attempts() is ordered ASC). Today there is always one attempt,
     * so this pins the contract before provider chaining is enabled.
     */
    public function test_runner_uses_the_latest_attempt_by_sequence(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);

        $second = new SearchProviderAttempt();
        $second->search_job_uuid = $job->uuid;
        $second->provider = 'prospeo';
        $second->sequence = 2;
        $second->status = 'running';
        $second->idempotency_key = (string) Str::uuid();
        $second->provider_reference = 'ref-second';
        $second->save();

        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->once()
            ->with('ref-second')
            ->andReturn(['state' => 'pending', 'progress' => 45]);

        $calls = 0;
        $out = (new SearchJobRunner($provider, $this->fakeImporter($calls)))->runJob($job->uuid);

        $this->assertSame(SearchJob::STATUS_RUNNING, $out['status'] ?? null);
        $this->assertSame(45, SearchJob::query()->where('uuid', $job->uuid)->value('progress'));
    }

    public function test_completed_job_finalizes_once_and_releases_fingerprint(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 95);
        $ref = $job->attempts()->first()->provider_reference;

        $provider = $this->fakeProvider([
            'status' => ['state' => 'completed', 'progress' => 100],
            'results' => [['sourceRecordId' => 'u1', 'promoted_data' => ['people' => ['id' => 'p-1']]]],
        ]);
        $importerCalls = 0;
        $runner = new SearchJobRunner($provider, $this->fakeImporter($importerCalls));

        // First call finalizes.
        $out = $runner->runJob($job->uuid);

        $this->assertSame(SearchJob::STATUS_SUCCEEDED, $out['status']);
        $this->assertSame(1, $importerCalls);

        $job->refresh();
        $this->assertSame(SearchJob::STATUS_SUCCEEDED, $job->status);
        $this->assertNull($job->active_fingerprint);

        // Second (racing) call no-ops — importer NOT called again.
        $out2 = $runner->runJob($job->uuid);
        $this->assertSame('succeeded', $out2['status']);
        $this->assertSame(1, $importerCalls);
    }

    /**
     * H3: provider HTTP calls (results + acknowledge) must run OUTSIDE the DB
     * transaction/lock, so a slow provider cannot hold a row lock for 30s.
     */
    public function test_provider_http_calls_run_outside_db_transaction(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 95);

        $levels = [];
        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->once()
            ->andReturn(['state' => 'completed', 'progress' => 100]);
        $provider->shouldReceive('results')->once()
            ->andReturnUsing(function () use (&$levels) {
                $levels['results'] = \DB::transactionLevel();

                return [['sourceRecordId' => 'u1', 'promoted_data' => ['people' => ['id' => 'p-1']]]];
            });
        $provider->shouldReceive('acknowledge')->once()
            ->andReturnUsing(function () use (&$levels) {
                $levels['acknowledge'] = \DB::transactionLevel();

                return ['acknowledged' => true];
            });
        $importerCalls = 0;

        (new SearchJobRunner($provider, $this->fakeImporter($importerCalls)))->runJob($job->uuid);

        $this->assertSame(1, $importerCalls);
        $this->assertSame(0, $levels['results'] ?? null, 'results() must run outside any DB transaction');
        $this->assertSame(0, $levels['acknowledge'] ?? null, 'acknowledge() must run outside any DB transaction');
    }

    /**
     * 7a: SearchJobService stores the Python service's `job_uuid` in
     * search_provider_attempts.provider_reference (owner decision: option A).
     * The real PythonProviderServiceClient is driven via Http::fake(); no live
     * service, no live network. search_jobs is NOT touched (no provider_reference col).
     */
    public function test_create_attempt_stores_python_job_uuid_in_provider_reference(): void
    {
        $base = (string) config('searchjobs.provider_service_base_url');
        \Illuminate\Support\Facades\Http::fake([
            $base . '/internal/jobs' => \Illuminate\Support\Facades\Http::response(['job_uuid' => 'py-uuid-777'], 202),
        ]);

        $user = $this->user();
        $service = new \App\Services\SearchJobs\SearchJobService(new \App\Services\SearchJobs\PythonProviderServiceClient());

        $result = $service->findOrCreate($user, ['name' => 'Eoghan Mccabe']);
        $job = SearchJob::query()->where('uuid', $result['jobUuid'])->firstOrFail();

        $ref = $job->attempts()->first()->provider_reference;
        $this->assertSame('py-uuid-777', $ref);

        // The reference is stored on the ATTEMPT, not on search_jobs.
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('search_jobs', 'provider_reference'));
    }

    // ---- P4: null provider_reference grace window --------------------------

    public function test_fresh_job_without_provider_reference_stays_running(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 0);
        SearchProviderAttempt::where('search_job_uuid', $job->uuid)->update(['provider_reference' => null]);

        $provider = $this->fakeProvider(['status' => ['state' => 'pending']]);
        $importerCalls = 0;
        $runner = new SearchJobRunner($provider, $this->fakeImporter($importerCalls));

        $out = $runner->runJob($job->uuid);

        $this->assertSame('awaiting_provider_ref', $out['note'] ?? null);
        $this->assertSame(SearchJob::STATUS_RUNNING, $job->fresh()->status);
        $this->assertSame('running', SearchProviderAttempt::where('search_job_uuid', $job->uuid)->first()->status);
    }

    public function test_old_job_without_provider_reference_fails_job_and_attempt(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 0);
        SearchProviderAttempt::where('search_job_uuid', $job->uuid)->update(['provider_reference' => null]);
        SearchJob::whereKey($job->uuid)->update(['created_at' => now()->subMinutes(5), 'started_at' => now()->subMinutes(5)]);

        $provider = $this->fakeProvider(['status' => ['state' => 'pending']]);
        $importerCalls = 0;
        $runner = new SearchJobRunner($provider, $this->fakeImporter($importerCalls));

        $out = $runner->runJob($job->uuid);

        $this->assertSame(SearchJob::STATUS_FAILED, $out['status']);
        $job->refresh();
        $this->assertSame(SearchJob::STATUS_FAILED, $job->status);
        $this->assertNull($job->active_fingerprint);

        $attempt = SearchProviderAttempt::where('search_job_uuid', $job->uuid)->first();
        $this->assertSame('failed', $attempt->status);
        $this->assertSame('failed', $attempt->outcome);
    }

    // ---- P5: stale job age fence -------------------------------------------

    public function test_stale_in_flight_job_is_failed_and_fingerprint_released(): void
    {
        config(['searchjobs.stale_job_age_seconds' => 60]);

        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 10);
        SearchJob::whereKey($job->uuid)->update(['started_at' => now()->subMinutes(10)]);

        $provider = $this->fakeProvider(['status' => ['state' => 'processing', 'progress' => 50]]);
        $importerCalls = 0;
        $runner = new SearchJobRunner($provider, $this->fakeImporter($importerCalls));

        $out = $runner->runJob($job->uuid);

        $this->assertSame(SearchJob::STATUS_FAILED, $out['status']);
        $this->assertSame('stale_job', $out['error'] ?? null);

        $job->refresh();
        $this->assertSame(SearchJob::STATUS_FAILED, $job->status);
        $this->assertNull($job->active_fingerprint);

        $attempt = SearchProviderAttempt::where('search_job_uuid', $job->uuid)->first();
        $this->assertSame('failed', $attempt->status);
        $this->assertSame('failed', $attempt->outcome);
    }

    public function test_fresh_in_flight_job_is_not_fenced_by_stale_age(): void
    {
        config(['searchjobs.stale_job_age_seconds' => 3600]);

        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 10);

        $provider = $this->fakeProvider(['status' => ['state' => 'processing', 'progress' => 55]]);
        $importerCalls = 0;
        $runner = new SearchJobRunner($provider, $this->fakeImporter($importerCalls));

        $runner->runJob($job->uuid);

        $job->refresh();
        $this->assertSame(SearchJob::STATUS_RUNNING, $job->status);
        $this->assertSame(55, (int) $job->progress);
    }

    // ---- P7/P8: search-jobs:run command robustness --------------------------

    public function test_search_jobs_run_command_continues_after_one_job_throws(): void
    {
        $user = $this->user();
        $a = $this->makeJob($user, SearchJob::STATUS_RUNNING, 0);
        $b = $this->makeJob($user, SearchJob::STATUS_RUNNING, 0);

        $calls = new \ArrayObject();
        $provider = $this->fakeProvider(['status' => ['state' => 'pending']]);
        $runner = new class($provider, $calls) extends SearchJobRunner {
            public function __construct($provider, public \ArrayObject $calls)
            {
                parent::__construct($provider, new class extends PromotedDataImporter {
                    public function importResults(array $records): int { return 0; }
                });
            }

            public function runJob(string $searchJobUuid): array
            {
                $this->calls[] = $searchJobUuid;

                if (count($this->calls) === 1) {
                    throw new \RuntimeException('boom: first job fails');
                }

                return ['uuid' => $searchJobUuid, 'status' => SearchJob::STATUS_RUNNING];
            }
        };

        $this->app->instance(SearchJobRunner::class, $runner);

        $this->artisan('search-jobs:run')->assertExitCode(0);

        $this->assertCount(2, $calls->getArrayCopy(), 'the second job must still be processed after the first throws');
    }

    public function test_search_jobs_run_command_clamps_limit(): void
    {
        $user = $this->user();
        $this->makeJob($user, SearchJob::STATUS_RUNNING, 0);

        $calls = new \ArrayObject();
        $provider = $this->fakeProvider(['status' => ['state' => 'pending']]);
        $runner = new class($provider, $calls) extends SearchJobRunner {
            public function __construct($provider, public \ArrayObject $calls)
            {
                parent::__construct($provider, new class extends PromotedDataImporter {
                    public function importResults(array $records): int { return 0; }
                });
            }

            public function runJob(string $searchJobUuid): array
            {
                $this->calls[] = $searchJobUuid;

                return ['uuid' => $searchJobUuid, 'status' => SearchJob::STATUS_RUNNING];
            }
        };

        $this->app->instance(SearchJobRunner::class, $runner);

        // --limit=0 must clamp to 1 (not process zero jobs).
        $this->artisan('search-jobs:run', ['--limit' => 0])->assertExitCode(0);
        $this->assertCount(1, $calls->getArrayCopy());
    }

    public function test_search_jobs_run_command_picks_the_oldest_updated_active_jobs_first(): void
    {
        $user = $this->user();
        $j1 = $this->makeJob($user, SearchJob::STATUS_RUNNING, 10);
        $j2 = $this->makeJob($user, SearchJob::STATUS_RUNNING, 10);
        $j3 = $this->makeJob($user, SearchJob::STATUS_RUNNING, 10);

        // created_at: j1 oldest -> j3 newest (the old latest(created_at) order).
        // updated_at: j3 oldest -> j1 newest (the new order).
        $now = now();
        SearchJob::where('uuid', $j1->uuid)->update(['created_at' => $now->copy()->subMinutes(30), 'updated_at' => $now]);
        SearchJob::where('uuid', $j2->uuid)->update(['created_at' => $now->copy()->subMinutes(20), 'updated_at' => $now->copy()->subMinutes(20)]);
        SearchJob::where('uuid', $j3->uuid)->update(['created_at' => $now->copy()->subMinutes(10), 'updated_at' => $now->copy()->subMinutes(30)]);

        $calls = new \ArrayObject();
        $provider = $this->fakeProvider(['status' => ['state' => 'pending']]);
        $runner = new class($provider, $calls) extends SearchJobRunner {
            public function __construct($provider, public \ArrayObject $calls)
            {
                parent::__construct($provider, new class extends PromotedDataImporter {
                    public function importResults(array $records): int { return 0; }
                });
            }

            public function runJob(string $searchJobUuid): array
            {
                $this->calls[] = $searchJobUuid;

                return ['uuid' => $searchJobUuid, 'status' => SearchJob::STATUS_RUNNING];
            }
        };

        $this->app->instance(SearchJobRunner::class, $runner);

        // More active jobs (3) than the limit (2): the two OLDEST updated_at win.
        $this->artisan('search-jobs:run', ['--limit' => 2])->assertExitCode(0);

        $this->assertSame([$j3->uuid, $j2->uuid], $calls->getArrayCopy());
    }

    public function test_batch_of_only_existing_people_finishes_succeeded_not_no_results(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);

        Person::create(['id' => 'existing-a', 'first_name' => 'A', 'last_name' => 'A', 'linkedin_url' => 'https://linkedin.com/in/a']);
        Person::create(['id' => 'existing-b', 'first_name' => 'B', 'last_name' => 'B', 'linkedin_url' => 'https://linkedin.com/in/b']);

        $provider = $this->fakeProvider([
            'status' => ['state' => 'completed', 'progress' => 100],
            'results' => [
                ['promoted_data' => ['people' => ['id' => 'new-a', 'first_name' => 'A', 'last_name' => 'A', 'linkedin_url' => 'https://linkedin.com/in/a']]],
                ['promoted_data' => ['people' => ['id' => 'new-b', 'first_name' => 'B', 'last_name' => 'B', 'linkedin_url' => 'https://linkedin.com/in/b']]],
            ],
        ]);

        $out = (new SearchJobRunner($provider, new PromotedDataImporter()))->runJob($job->uuid);

        $fresh = SearchJob::query()->where('uuid', $job->uuid)->firstOrFail();
        $this->assertSame(SearchJob::STATUS_SUCCEEDED, $fresh->status, 'existing people count as present, never no_results');
        $this->assertSame(2, (int) $fresh->result_count);
        $this->assertNull($fresh->active_fingerprint);
        $this->assertSame(2, Person::count(), 'no duplicate people rows');
        $this->assertSame(SearchJob::STATUS_SUCCEEDED, $out['status']);
    }

    public function test_stale_default_has_a_margin_over_the_provider_max_wait(): void
    {
        // The provider service times a job out at JOB_MAX_WAIT_SEC (1800 s). The
        // Laravel stale fence must be strictly larger so a legitimate job is never
        // cut off by the reconciler.
        $this->assertGreaterThan(1800, (int) config('searchjobs.stale_job_age_seconds'));
    }

    public function test_importer_failure_is_counted_and_fails_terminally_after_the_limit(): void
    {
        $user = $this->user();
        $job = $this->makeJob($user, SearchJob::STATUS_RUNNING, 40);

        $provider = \Mockery::mock(SearchProviderContract::class);
        $provider->shouldReceive('status')->andReturn(['state' => 'completed', 'progress' => 100]);
        $provider->shouldReceive('results')->andReturn([['promoted_data' => ['people' => ['id' => 'p1', 'first_name' => 'A', 'last_name' => 'B']]]]);
        $provider->shouldReceive('acknowledge')->andReturn([]);

        $importer = \Mockery::mock(PromotedDataImporter::class);
        $importer->shouldReceive('importResults')->andThrow(new \RuntimeException('db constraint'));

        $runner = new SearchJobRunner($provider, $importer);

        $out1 = $runner->runJob($job->uuid);
        $fresh = SearchJob::query()->where('uuid', $job->uuid)->firstOrFail();
        $this->assertSame(SearchJob::STATUS_RUNNING, $fresh->status);
        $this->assertSame('import_failed', $out1['note'] ?? null);

        $runner->runJob($job->uuid);
        $fresh->refresh();
        $this->assertSame(SearchJob::STATUS_RUNNING, $fresh->status);

        $runner->runJob($job->uuid);
        $fresh->refresh();
        $this->assertSame(SearchJob::STATUS_FAILED, $fresh->status, 'third failure is terminal');
        $this->assertNull($fresh->active_fingerprint);

        $attempt = SearchProviderAttempt::where('search_job_uuid', $job->uuid)->firstOrFail();
        $this->assertSame('failed', $attempt->status);
        $this->assertSame(3, (int) ($attempt->metadata['import_failures'] ?? 0));
    }
}
