<?php

namespace Tests\Feature;

use App\Contracts\AIProvider;
use App\Models\CreditHold;
use App\Models\CreditTransaction;
use App\Models\EmailScraperJob;
use App\Models\GeneratedMessage;
use App\Models\Person;
use App\Models\RevealedContact;
use App\Models\SearchJob;
use App\Models\SearchProviderAttempt;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\AiGenCreditService;
use App\Services\CreditService;
use App\Services\MessageGenerationService;
use App\Services\PromotedDataImporter;
use App\Services\SearchJobs\SearchJobRunner;
use App\Services\SearchJobs\SearchProviderContract;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * TASK 1 — VERIFY, DO NOT FIX.
 *
 * Reproducers for the reviewer's suspected problems (A–F). Each test asserts
 * the CURRENT (suspected-buggy) behaviour so the suite stays green; a failure
 * here means the implementation changed and the finding must be re-reviewed.
 *
 * Run: php vendor/bin/phpunit --group known-issue
 */
#[Group('known-issue')]
class CreditFlowRegressionTest extends TestCase
{
    private const SECRET = 'test_jvzipn_secret';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('monthly_search_limit')->default(0);
            $t->integer('daily_search_limit')->default(0);
            $t->integer('max_results_per_query')->default(30);
            $t->integer('ai_gen_limit')->default(0);
            $t->decimal('price', 8, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        foreach ([
            ['slug' => 'starter', 'name' => 'Starter', 'reveal_monthly_credits' => 300, 'ai_gen_limit' => 300],
            ['slug' => 'pro', 'name' => 'Pro', 'reveal_monthly_credits' => 1000, 'ai_gen_limit' => 1000],
        ] as $p) {
            SubscriptionPlan::create($p);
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
            $t->timestamp('suspended_at')->nullable();
            $t->string('suspended_reason', 16)->nullable();
            $t->string('subscription_source', 32)->nullable();
            $t->string('subscription_product_id', 64)->nullable();
            $t->string('jvzoo_bill_event_key', 64)->nullable();
            $t->decimal('subscription_price_paid', 10, 2)->nullable();
            $t->string('subscription_currency', 3)->nullable()->default('USD');
            $t->timestamp('last_credit_reset_at')->nullable();
            $t->timestamp('ai_gen_last_reset_at')->nullable();
            $t->timestamps();
        });

        Schema::create('people', function ($t) {
            $t->uuid('id')->primary();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('company')->nullable();
            $t->string('position')->nullable();
            $t->string('location')->nullable();
            $t->json('skills')->nullable();
            $t->timestamps();
        });

        Schema::create('experience', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            $t->string('company');
            $t->string('position');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->boolean('current')->default(false);
            $t->timestamps();
        });

        Schema::create('education', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            $t->string('institution');
            $t->string('degree')->nullable();
            $t->string('field')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamps();
        });

        Schema::create('credit_transactions', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->integer('amount');
            $t->string('type');
            $t->string('description')->nullable();
            $t->string('reference_id')->nullable();
            $t->timestamps();
        });

        Schema::create('credit_holds', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->string('wallet', 16)->default('reveal');
            $t->enum('source', ['monthly', 'topup']);
            $t->integer('amount');
            $t->enum('status', ['held', 'captured', 'released'])->default('held');
            $t->string('holdable_type')->nullable();
            $t->unsignedBigInteger('holdable_id')->nullable();
            $t->string('reference_id')->nullable();
            $t->string('description')->nullable();
            $t->unsignedBigInteger('credit_transaction_id')->nullable();
            $t->unsignedBigInteger('release_transaction_id')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('captured_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
        });

        Schema::create('email_scraper_jobs', function ($t) {
            $t->id();
            $t->char('job_uuid', 36);
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('pending');
            $t->integer('progress')->default(0);
            $t->text('error_message')->nullable();
            $t->json('search_params')->nullable();
            $t->string('search_type')->default('contact_enrichment');
            $t->string('match_type');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique('job_uuid');
        });

        Schema::create('revealed_contacts', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->uuid('person_id');
            $t->string('type');
            $t->unsignedBigInteger('credit_transaction_id')->nullable();
            $t->timestamps();
        });

        Schema::create('my_contacts', function ($t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->uuid('person_id');
            $t->string('source')->default('manual');
            $t->boolean('is_revealed')->default(false);
            $t->timestamp('revealed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('generated_messages', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->uuid('contact_id');
            $t->string('email')->nullable();
            $t->text('instruction');
            $t->string('tone')->nullable();
            $t->string('length')->nullable();
            $t->string('personalization_mode');
            $t->json('selected_context');
            $t->text('subject')->nullable();
            $t->longText('body');
            $t->string('provider')->nullable();
            $t->string('model')->nullable();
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

        Schema::create('password_reset_tokens', function ($t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('user_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('avatar_url')->nullable();
            $t->text('bio')->nullable();
            $t->string('phone')->nullable();
            $t->string('location')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        Schema::create('jvzoo_ipn_events', function ($t) {
            $t->id();
            $t->string('event_key', 64)->unique();
            $t->string('receipt', 128)->nullable();
            $t->string('transaction_type', 32)->nullable();
            $t->string('product_id', 64)->nullable();
            $t->string('status', 16)->default('received');
            $t->text('error')->nullable();
            $t->json('payload');
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('payment_unfulfilled_events', function ($t) {
            $t->id();
            $t->string('provider', 32);
            $t->string('event_id', 255);
            $t->string('event_type', 64)->nullable();
            $t->string('event_kind', 32);
            $t->string('reference', 255)->nullable();
            $t->json('metadata')->nullable();
            $t->string('reason', 64);
            $t->string('status', 16)->default('pending');
            $t->timestamp('replayed_at')->nullable();
            $t->timestamps();
            $t->unique(['provider', 'event_id']);
        });

        Schema::create('search_jobs', function ($t) {
            $t->char('uuid', 36)->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('fingerprint', 64)->nullable();
            $t->string('active_fingerprint', 64)->nullable()->unique();
            $t->enum('status', [
                'pending', 'running', 'succeeded', 'no_results',
                'failed', 'timed_out', 'cancelled', 'superseded',
            ])->default('pending');
            $t->smallInteger('progress')->default(0);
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
            $t->string('provider_reference')->nullable()->unique();
            $t->string('idempotency_key')->nullable()->unique();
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

        config([
            'jvzoo.ipn_secret' => self::SECRET,
            'jvzoo.ops_email' => null,
            'jvzoo.products' => [
                '111' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => 30, 'grace_days' => 2],
            ],
        ]);
    }

    // ---- helpers -----------------------------------------------------------

    private function user(array $attrs = []): User
    {
        return User::create($attrs + [
            'name' => 'Repro',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
        ]);
    }

    private function person(?string $email = null, ?string $phone = null): Person
    {
        return Person::create([
            'id' => (string) Str::uuid(),
            'first_name' => 'Hold',
            'last_name' => 'Contact',
            'email' => $email,
            'phone' => $phone,
        ]);
    }

    private function headers(User $u): array
    {
        return [
            'Authorization' => 'Bearer ' . $u->createToken('t')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    private function reveal(User $u, Person $p, string $type = 'email')
    {
        return $this->postJson("/api/people/{$p->id}/reveal", ['type' => $type], $this->headers($u));
    }

    private function signed(array $fields): array
    {
        $keys = array_values(array_filter(array_keys($fields), fn ($k) => $k !== 'cverify'));
        sort($keys);
        $pop = '';
        foreach ($keys as $k) {
            $pop .= $fields[$k] . '|';
        }
        $fields['cverify'] = strtoupper(substr(sha1($pop . self::SECRET), 0, 8));

        return $fields;
    }

    private function ipnPayload(array $overrides = []): array
    {
        return $this->signed(array_merge([
            'ccustname' => 'Jane Buyer',
            'ccustemail' => 'jane@example.com',
            'cproditem' => '111',
            'cprodtype' => 'RECURRING',
            'ctransaction' => 'SALE',
            'ctransamount' => '3.00',
            'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700000000',
            'ctransvendor' => 'vendor',
            'cupsellreceipt' => '',
            'cvendthru' => '',
        ], $overrides));
    }

    private function postIpn(array $fields)
    {
        return $this->post('/api/jvzoo/ipn', $fields, ['Accept' => 'application/json']);
    }

    private function makeSearchJob(User $user, string $status = SearchJob::STATUS_RUNNING): SearchJob
    {
        $job = new SearchJob();
        $job->uuid = (string) Str::uuid();
        $job->user_id = $user->id;
        $job->name = 'Repro';
        $job->active_fingerprint = hash('sha256', (string) Str::uuid());
        $job->status = $status;
        $job->progress = 10;
        $job->save();

        $attempt = new SearchProviderAttempt();
        $attempt->search_job_uuid = $job->uuid;
        $attempt->provider = 'own_api';
        $attempt->sequence = 1;
        $attempt->status = 'running';
        $attempt->idempotency_key = (string) Str::uuid();
        $attempt->provider_reference = 'ref-' . substr($job->uuid, 0, 8);
        $attempt->save();

        $job->update(['current_attempt_id' => $attempt->id]);

        return $job->fresh();
    }

    // =====================================================================
    // A. Hold TTL runs from job creation; worker completes AFTER the hold
    //    was released as timed out. What does the user end up with?
    // =====================================================================

    public function test_A_queued_hold_survives_its_ttl_window_and_a_late_completion_is_logged(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 1]);
        $person = $this->person();

        $this->reveal($user, $person)->assertStatus(202);

        $job = EmailScraperJob::firstOrFail();
        $hold = CreditHold::firstOrFail();
        $this->assertTrue($hold->expires_at->between(now()->addMinutes(59), now()->addMinutes(61)));

        // Still inside the queued TTL: the reconciler leaves the hold alone.
        $this->travel(30)->minutes();
        $this->artisan('email-scraper:reconcile')->assertExitCode(0);
        $this->assertSame('held', $hold->fresh()->status);
        $this->assertSame('pending', $job->fresh()->status);

        // Past the queued TTL: job fails and the credit is refunded.
        $this->travel(31)->minutes();
        $this->artisan('email-scraper:reconcile')->assertExitCode(0);

        $this->assertSame('released', $hold->fresh()->status);
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertSame(1, (int) $user->fresh()->reveal_monthly_credits, 'credit was refunded');

        // The external worker was still working and finishes the job later.
        $this->travel(2)->minutes();
        $person->update(['email' => 'found@example.com']);
        $job->update(['status' => 'completed', 'progress' => 100, 'completed_at' => now()]);

        $this->artisan('email-scraper:reconcile')->assertExitCode(0);

        // Still no reveal for the refunded user; the drop is surfaced as a log
        // warning (`logCompletedAfterRelease`, asserted in RevealHoldTest).
        $this->assertSame(0, RevealedContact::count(), 'no reveal written');
        $this->assertSame(1, (int) $user->fresh()->reveal_monthly_credits, 'still refunded');
        $this->assertSame('completed', $job->fresh()->status, 'late worker overwrote failed');
        $this->assertSame(0, DB::table('payment_unfulfilled_events')->count(), 'no dead-letter/alert row');
    }

    // =====================================================================
    // B. Worker claim atomicity / two workers / stuck processing.
    // =====================================================================

    public function test_B_no_claim_two_workers_both_fetch_results_only_one_imports(): void
    {
        $user = $this->user();
        $job = $this->makeSearchJob($user);

        $provider = new class implements SearchProviderContract {
            public int $statusCalls = 0;
            public int $resultsCalls = 0;
            public $onStatus = null;

            public function start(array $criteria, string $idempotencyKey): array
            {
                return ['providerReference' => 'x', 'state' => 'queued'];
            }

            public function status(string $ref): array
            {
                $this->statusCalls++;
                if ($this->onStatus) {
                    ($this->onStatus)();
                }

                return ['state' => 'completed', 'progress' => 100];
            }

            public function results(string $ref): array
            {
                $this->resultsCalls++;

                return [['first_name' => 'A', 'last_name' => 'B']];
            }

            public function acknowledge(string $ref): array
            {
                return ['reference' => $ref, 'acknowledged' => true];
            }
        };

        $imports = 0;
        $importer = \Mockery::mock(PromotedDataImporter::class);
        $importer->shouldReceive('importResults')->andReturnUsing(function (array $r) use (&$imports) {
            $imports++;

            return count($r);
        });

        // Two workers (two runner instances) race the SAME job. Worker B is
        // triggered from inside worker A's first provider status() call, i.e.
        // while A is mid-flight and the job is still non-terminal.
        $a = new SearchJobRunner($provider, $importer);
        $b = new SearchJobRunner($provider, $importer);
        $raced = false;
        $provider->onStatus = function () use (&$raced, $b, $job) {
            if (! $raced) {
                $raced = true;
                $b->runJob($job->uuid);
            }
        };

        $a->runJob($job->uuid);

        // FINDING: no claim/lease — both workers poll status AND download results
        // (2 provider results fetches). Only the row lock prevents a double import.
        $this->assertSame(2, $provider->statusCalls);
        $this->assertSame(2, $provider->resultsCalls, 'duplicate provider results fetch');
        $this->assertSame(1, $imports, 'row lock keeps import single');
        $this->assertSame(SearchJob::STATUS_SUCCEEDED, $job->fresh()->status);
    }

    public function test_B_a_worker_that_dies_mid_flight_leaves_no_lease_and_job_stays_running(): void
    {
        $user = $this->user();
        $job = $this->makeSearchJob($user, SearchJob::STATUS_RUNNING);

        $provider = new class implements SearchProviderContract {
            public function start(array $c, string $k): array { return ['providerReference' => 'x', 'state' => 'queued']; }
            public function status(string $ref): array { return ['state' => 'processing', 'progress' => 30]; }
            public function results(string $ref): array { return []; }
            public function acknowledge(string $ref): array { return []; }
        };
        $importer = \Mockery::mock(PromotedDataImporter::class);
        $importer->shouldNotReceive('importResults');

        (new SearchJobRunner($provider, $importer))->runJob($job->uuid);

        // No processing/lease state exists: the row is still 'running' and the
        // next tick simply polls the provider again (no stuck 'processing' row
        // is ever written by Laravel).
        $this->assertSame('running', $job->fresh()->status);
        $this->assertSame('running', SearchProviderAttempt::first()->status);
    }

    // =====================================================================
    // C. Concurrency: 1 credit + parallel discovery; discovery + direct reveal;
    //    AI credits charged AFTER the provider call.
    // =====================================================================

    public function test_C_one_credit_and_20_discovery_requests_yield_one_job_one_hold(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 1]);
        $person = $this->person();

        for ($i = 0; $i < 20; $i++) {
            $this->reveal($user, $person)->assertStatus(202);
        }

        // NOTE: sequential (PHP test client). Parallel requests are serialized by
        // the users row lock in processDiscovery(); verified structurally, not raced.
        $this->assertSame(1, EmailScraperJob::count());
        $this->assertSame(1, CreditHold::count());
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);
    }

    public function test_C_zero_ai_credits_never_reach_the_provider(): void
    {
        $user = $this->user(['ai_gen_monthly_credits' => 0, 'ai_gen_topup_credits' => 0]);
        $person = $this->person('target@example.com');

        $provider = new class implements AIProvider {
            public int $calls = 0;

            public function generate(string $systemInstructions, string $userPrompt): array
            {
                $this->calls++;

                return ['subject' => 'S', 'body' => 'B', 'provider' => 'fake', 'model' => 'fake'];
            }
        };

        $service = new MessageGenerationService(
            $provider,
            app(\App\Services\ContactMessageContextBuilder::class),
            app(AiGenCreditService::class),
        );

        $failed = 0;
        for ($i = 0; $i < 5; $i++) {
            try {
                $service->generate($user->fresh(), $person, 'target@example.com', 'hi', 'professional', 'short', 'manual', []);
            } catch (\Throwable $e) {
                $failed++;
            }
        }

        // Fixed: the balance pre-check stops a zero-credit user before the provider.
        $this->assertSame(0, $provider->calls, '0 credits must not reach the provider');
        $this->assertSame(5, $failed);
        $this->assertSame(0, GeneratedMessage::count());
    }

    public function test_C_one_ai_credit_and_10_generates_make_one_provider_call(): void
    {
        $user = $this->user(['ai_gen_monthly_credits' => 1]);
        $person = $this->person('target@example.com');

        $provider = new class implements AIProvider {
            public int $calls = 0;

            public function generate(string $systemInstructions, string $userPrompt): array
            {
                $this->calls++;

                return ['subject' => 'S', 'body' => 'B', 'provider' => 'fake', 'model' => 'fake'];
            }
        };
        $this->app->instance(AIProvider::class, $provider);

        $service = new MessageGenerationService(
            $provider,
            app(\App\Services\ContactMessageContextBuilder::class),
            app(AiGenCreditService::class),
        );
        $ok = 0;
        $failed = 0;
        $firstError = null;

        for ($i = 0; $i < 10; $i++) {
            try {
                $service->generate($user->fresh(), $person, 'target@example.com', 'hi', 'professional', 'short', 'manual', []);
                $ok++;
            } catch (\Throwable $e) {
                $failed++;
                $firstError = $firstError ?? get_class($e) . ': ' . $e->getMessage();
            }
        }

        // Fixed: the credit is reserved BEFORE the provider call, so only the
        // winning request reaches the provider; the other 9 fail on the reserve.
        $this->assertSame(1, $provider->calls, 'provider calls for 1 credit (ok=' . $ok . ', failed=' . $failed . ', first=' . $firstError . ')');
        $this->assertSame(1, $ok);
        $this->assertSame(9, $failed);
        $this->assertSame(1, GeneratedMessage::count());
        $this->assertSame(0, (int) $user->fresh()->ai_gen_monthly_credits);
    }

    // =====================================================================
    // D. Reconciler resilience + scheduler withoutOverlapping expiry.
    // =====================================================================

    public function test_D_one_failing_hold_does_not_block_the_rest_of_the_batch(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 5]);

        $jobs = [];
        foreach (['a', 'b'] as $suffix) {
            $p = $this->person();
            $this->reveal($user, $p)->assertStatus(202);
            $jobs[$suffix] = EmailScraperJob::where('search_params->person_id', $p->id)->firstOrFail();
            $jobs[$suffix]->update(['status' => 'failed']);
        }

        $svc = new class extends CreditService {
            public int $calls = 0;

            public function releaseHold(CreditHold $hold, string $reason): ?CreditTransaction
            {
                $this->calls++;
                if ($this->calls === 1) {
                    throw new \RuntimeException('simulated failure on first hold');
                }

                return parent::releaseHold($hold, $reason);
            }
        };
        $this->app->instance(CreditService::class, $svc);

        $this->artisan('email-scraper:reconcile')->assertExitCode(0);

        $this->assertSame(2, $svc->calls, 'both holds attempted');
        $this->assertSame(1, CreditHold::where('status', 'released')->count(), 'second hold still processed');
        $this->assertSame(1, CreditHold::where('status', 'held')->count(), 'first hold left held');
    }

    public function test_D_scheduled_commands_use_a_10_minute_overlap_lock(): void
    {
        $this->artisan('schedule:list');

        $events = app(Schedule::class)->events();

        foreach (['email-scraper:reconcile', 'search-jobs:run'] as $needle) {
            $event = collect($events)->first(fn ($e) => str_contains((string) $e->command, $needle));

            $this->assertNotNull($event, "no scheduled event for {$needle}");
            // Fixed: a crashed run blocks the command for 10 minutes, not 24h.
            $this->assertSame(10, $event->expiresAt, "{$needle} overlap lock expiry");
        }
    }

    // =====================================================================
    // E. SALE/BILL credit semantics, suspended user, expiry, reset timestamps.
    // =====================================================================

    public function test_E_bill_sets_monthly_credits_instead_of_adding_and_repeats_idempotently(): void
    {
        $this->postIpn($this->ipnPayload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame(300, (int) $user->reveal_monthly_credits);

        // User spends 50 credits.
        $user->update(['reveal_monthly_credits' => 250]);

        $this->postIpn($this->ipnPayload([
            'ctransaction' => 'BILL', 'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1700600000',
        ]))->assertOk();

        // FINDING: BILL SETs the wallet to the plan amount (250 -> 300), it does
        // not ADD. Unused credits are wiped.
        $this->assertSame(300, (int) $user->fresh()->reveal_monthly_credits);

        // A second, distinct BILL keeps it at 300 (no stacking, no double-add).
        $this->postIpn($this->ipnPayload([
            'ctransaction' => 'BILL', 'ctransreceipt' => 'RCPT-1',
            'ctranstime' => '1703200000',
        ]))->assertOk();

        $this->assertSame(300, (int) $user->fresh()->reveal_monthly_credits);
        $this->assertSame(300, (int) $user->fresh()->ai_gen_monthly_credits);
    }

    public function test_E_bill_does_not_clear_a_refund_suspension_and_never_sets_reset_timestamps(): void
    {
        $this->postIpn($this->ipnPayload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        $this->postIpn($this->ipnPayload([
            'ctransaction' => 'RFND', 'ctransreceipt' => 'RCPT-1', 'ctranstime' => '1700500000',
        ]))->assertOk();

        $this->assertNotNull($user->fresh()->suspended_at, 'RFND suspends');
        $this->assertSame('RFND', $user->fresh()->suspended_reason);

        // Fixed: a later BILL does not lift a refund suspension (only INSF).
        $this->postIpn($this->ipnPayload([
            'ctransaction' => 'BILL', 'ctransreceipt' => 'RCPT-1', 'ctranstime' => '1700600000',
        ]))->assertOk();

        $this->assertNotNull($user->fresh()->suspended_at, 'BILL must not un-suspend a refunded account');
        $this->assertSame('RFND', $user->fresh()->suspended_reason);

        // last_credit_reset_at / ai_gen_last_reset_at are never written by BILL/SALE.
        $this->assertNull($user->fresh()->last_credit_reset_at);
        $this->assertNull($user->fresh()->ai_gen_last_reset_at);
    }

    public function test_E_bill_after_expiry_extends_from_now(): void
    {
        $this->postIpn($this->ipnPayload())->assertOk();
        $user = User::where('email', 'jane@example.com')->firstOrFail();

        $this->travel(8)->days(); // trial (7 days) has expired

        $this->postIpn($this->ipnPayload([
            'ctransaction' => 'BILL', 'ctransreceipt' => 'RCPT-1', 'ctranstime' => '1700600000',
        ]))->assertOk();

        $fresh = $user->fresh();
        $this->assertTrue($fresh->subscription_expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()),
            'BILL after expiry renews from now, not from the old expiry');
    }

    // =====================================================================
    // F. Drift check command + capture/release on the same hold.
    // =====================================================================

    public function test_E_search_params_person_id_as_int_still_matches_the_existing_job(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 5]);

        // A numeric person id whose job row stores person_id as a JSON number.
        $person = Person::create(['id' => '123', 'first_name' => 'Num', 'last_name' => 'Pid']);
        $job = EmailScraperJob::create([
            'user_id' => $user->id,
            'job_uuid' => (string) Str::uuid(),
            'status' => 'pending',
            'match_type' => 'email',
            'search_params' => ['person_id' => 123],
        ]);

        $resp = $this->reveal($user, $person)->assertStatus(202);

        // If the JSON int does not match the string lookup, a SECOND job is
        // created instead of returning the in-flight one.
        $this->assertSame(1, EmailScraperJob::count(), 'existing int-typed job was not found -> duplicate job created: ' . json_encode($resp->json()));
    }

    public function test_E_active_hold_finds_an_int_typed_person_id(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 5]);
        $person = Person::create(['id' => '123', 'first_name' => 'Num', 'last_name' => 'Pid', 'email' => 'num@example.com']);

        $job = EmailScraperJob::create([
            'user_id' => $user->id,
            'job_uuid' => (string) Str::uuid(),
            'status' => 'processing',
            'match_type' => 'email',
            'search_params' => ['person_id' => 123],
        ]);

        app(CreditService::class)->hold($user->id, 1, 'Hold', $job->job_uuid, $job, now()->addMinutes(15));
        $this->assertSame(4, (int) $user->fresh()->reveal_monthly_credits);

        $this->reveal($user, $person)->assertStatus(200);

        // The hold must be captured (not charged a second time).
        $this->assertSame('captured', CreditHold::firstOrFail()->status);
        $this->assertSame(4, (int) $user->fresh()->reveal_monthly_credits, 'double charge: the hold was not found');
        $this->assertSame(1, RevealedContact::count());
    }

    public function test_F_no_credit_drift_check_command_exists(): void
    {
        $names = array_keys(Artisan::all());

        $matches = array_values(array_filter($names, fn ($n) => str_contains($n, 'credit')));

        // FINDING: there is no credits:health / drift-check command.
        $this->assertSame([], $matches);
    }

    public function test_F_capture_then_release_on_the_same_hold_is_idempotent(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 1]);
        $person = $this->person();
        $this->reveal($user, $person)->assertStatus(202);

        $hold = CreditHold::firstOrFail();
        $credits = app(CreditService::class);

        $this->assertTrue($credits->captureHold($hold));
        $this->assertNull($credits->releaseHold($hold->fresh(), 'late refund'));

        $this->assertSame('captured', $hold->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits, 'captured credit stays spent');
        $this->assertSame(0, CreditTransaction::where('type', 'reveal_credit_refund')->count(), 'no refund row');

    }

    public function test_F_release_then_capture_on_the_same_hold_is_idempotent(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 1]);
        $person = $this->person();
        $this->reveal($user, $person)->assertStatus(202);

        $hold = CreditHold::firstOrFail();
        $credits = app(CreditService::class);

        $credits->releaseHold($hold, 'refund');
        $this->assertFalse($credits->captureHold($hold->fresh()));
        $this->assertSame(1, (int) $user->fresh()->reveal_monthly_credits, 'refunded once, no double refund');
        $this->assertSame(1, CreditTransaction::where('type', 'reveal_credit_refund')->count());
    }

    public function test_F_release_hold_for_missing_user_writes_no_refund_ledger_row(): void
    {
        $user = $this->user(['reveal_monthly_credits' => 1]);
        $person = $this->person();
        $this->reveal($user, $person)->assertStatus(202);
        $hold = CreditHold::firstOrFail();

        // Simulate an orphaned hold (user row gone; FK is bypassed by disabling checks).
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('users')->where('id', $user->id)->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        // Fixed: no user row to refund -> the hold is closed WITHOUT a refund
        // ledger row (no FK violation, no infinite reconciler retry).
        $tx = app(CreditService::class)->releaseHold($hold, 'Refund: orphan');

        $this->assertNull($tx);
        $this->assertSame('released', $hold->fresh()->status);
        $this->assertNull($hold->fresh()->release_transaction_id);
        $this->assertSame(0, CreditTransaction::where('type', 'reveal_credit_refund')->where('user_id', $user->id)->count());
    }
}


