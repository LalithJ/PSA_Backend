<?php

namespace Tests\Feature;

use App\Models\CreditHold;
use App\Models\EmailScraperJob;
use App\Models\Person;
use App\Models\RevealedContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Two-phase reveal credits: hold at discovery -> capture on found, release on
 * fail / timeout / empty. The server finalizes without a browser
 * (`email-scraper:reconcile`), and the SPA finalize call captures the same
 * hold instead of charging a second time.
 */
class RevealHoldTest extends TestCase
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

        foreach ([
            'credit_holds', 'email_scraper_jobs', 'revealed_contacts', 'my_contacts',
            'credit_transactions', 'personal_access_tokens', 'people', 'users', 'leads',
        ] as $t) {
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

        Schema::create('people', function ($t) {
            $t->uuid('id')->primary();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('email')->nullable();
            $t->string('phone')->nullable();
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

        Schema::create('leads', function ($t) {
            $t->id();
            $t->string('linkedin_slug')->nullable();
            $t->string('linkedin_url')->nullable();
        });
    }

    private function makeUser(int $monthly = 5, int $topup = 0): User
    {
        return User::create([
            'name' => 'Hold Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'reveal_monthly_credits' => $monthly,
            'reveal_topup_credits' => $topup,
        ]);
    }

    private function makePerson(?string $email = null, ?string $phone = null): Person
    {
        return Person::create([
            'id' => (string) Str::uuid(),
            'first_name' => 'Hold',
            'last_name' => 'Contact',
            'email' => $email,
            'phone' => $phone,
        ]);
    }

    private function authHeaders(User $user): array
    {
        return [
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    private function reveal(User $user, Person $person, string $type = 'email')
    {
        return $this->postJson("/api/people/{$person->id}/reveal", ['type' => $type], $this->authHeaders($user));
    }

    private function reconcile(): void
    {
        $this->artisan('email-scraper:reconcile')->assertExitCode(0);
    }

    /** Start the real Python worker against the test DB (fake provider, sleeping). */
    private function spawnWorkerChild(float $delay, float $heartbeat)
    {
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psb_worker_calls_' . getmypid() . '.log';
        @unlink($log);

        $env = array_merge(getenv(), [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_USER' => 'lalith',
            'DB_PASSWORD' => '12345',
            'DB_NAME' => 'people_search_gui_test',
            'PYTHONUNBUFFERED' => '1',
        ]);

        $cmd = [
            'python',
            base_path('python/tests/worker_child.py'),
            'e2e',
            (string) $delay,
            $log,
            (string) $heartbeat,
        ];

        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);

        return ['proc' => $proc, 'pipes' => $pipes, 'log' => $log];
    }

    private function waitForChild(array $child, int $seconds = 20): void
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($child['proc']);
            if (! $status['running']) {
                break;
            }
            usleep(100_000);
        }

        $out = stream_get_contents($child['pipes'][1]);
        $err = stream_get_contents($child['pipes'][2]);
        fclose($child['pipes'][1]);
        fclose($child['pipes'][2]);
        proc_close($child['proc']);

        $this->assertStringNotContainsString('Traceback', (string) $err, 'worker crashed: ' . $err . ' / ' . $out);
    }

    public function test_discovery_holds_one_credit_and_creates_the_job(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202)->assertJsonPath('type', 'scraper_triggered');

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits);

        $job = EmailScraperJob::firstOrFail();
        $hold = CreditHold::firstOrFail();
        $this->assertSame('held', $hold->status);
        $this->assertSame('monthly', $hold->source);
        $this->assertSame(1, $hold->amount);
        $this->assertSame($job->id, (int) $hold->holdable_id);
        $this->assertSame($job->job_uuid, $hold->reference_id);
        $this->assertTrue($hold->expires_at->between(now()->addMinutes(59), now()->addMinutes(61)));

        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'amount' => -1,
            'type' => 'reveal_credit_deduction',
            'reference_id' => $job->job_uuid,
        ]);
    }

    public function test_one_credit_cannot_start_a_second_background_job(): void
    {
        $user = $this->makeUser(1);
        $a = $this->makePerson();
        $b = $this->makePerson();

        $this->reveal($user, $a)->assertStatus(202);
        $this->reveal($user, $b)->assertStatus(403)->assertJsonPath('system', 'reveal');

        $this->assertSame(1, EmailScraperJob::count());
        $this->assertSame(1, CreditHold::count());
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);
    }

    public function test_no_credits_means_no_job_and_no_hold(): void
    {
        $user = $this->makeUser(0, 0);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(403);

        $this->assertSame(0, EmailScraperJob::count());
        $this->assertSame(0, CreditHold::count());
    }

    public function test_finalize_after_discovery_captures_the_hold_without_a_second_charge(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();
        $headers = $this->authHeaders($user);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)->assertStatus(202);

        // The worker stored the email and completed the job.
        $person->update(['email' => json_encode(['found@acme.com'])]);
        EmailScraperJob::query()->update(['status' => 'completed']);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('value', json_encode(['found@acme.com']));

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'the hold is the payment, no second charge');
        $this->assertSame('captured', CreditHold::firstOrFail()->status);
        $this->assertSame(1, RevealedContact::count());
        $this->assertSame(1, DB::table('credit_transactions')->where('type', 'reveal_credit_deduction')->count());
        $this->assertSame(0, DB::table('credit_transactions')->where('type', 'reveal_credit_refund')->count());
    }

    public function test_reconcile_captures_a_completed_job_with_no_browser(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $person->update(['email' => json_encode(['found@acme.com'])]);
        EmailScraperJob::query()->update(['status' => 'completed']);

        $this->reconcile();

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits);
        $this->assertSame('captured', CreditHold::firstOrFail()->status);
        $this->assertDatabaseHas('revealed_contacts', [
            'user_id' => $user->id,
            'person_id' => $person->id,
            'type' => 'email',
        ]);
        $this->assertDatabaseHas('my_contacts', [
            'user_id' => $user->id,
            'person_id' => $person->id,
            'is_revealed' => true,
        ]);
        $this->assertSame(1, DB::table('credit_transactions')->where('type', 'reveal_credit_deduction')->count());

        // Idempotent: a second run changes nothing.
        $this->reconcile();
        $this->assertSame(1, RevealedContact::count());
        $this->assertSame(0, DB::table('credit_transactions')->where('type', 'reveal_credit_refund')->count());
    }

    public function test_reconcile_releases_a_failed_job_and_refunds_the_same_wallet(): void
    {
        $user = $this->makeUser(0, 5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $user->refresh();
        $this->assertSame(0, $user->reveal_monthly_credits);
        $this->assertSame(4, $user->reveal_topup_credits);
        $this->assertSame('topup', CreditHold::firstOrFail()->source);

        EmailScraperJob::query()->update(['status' => 'failed']);

        $this->reconcile();

        $user->refresh();
        $this->assertSame(0, $user->reveal_monthly_credits, 'refund must not land in the other wallet');
        $this->assertSame(5, $user->reveal_topup_credits);

        $hold = CreditHold::firstOrFail();
        $this->assertSame('released', $hold->status);
        $this->assertNotNull($hold->release_transaction_id);
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'amount' => 1,
            'type' => 'reveal_credit_refund',
            'reference_id' => $hold->reference_id,
        ]);
        $this->assertSame(0, RevealedContact::count());
    }

    public function test_reconcile_releases_an_expired_hold_and_fails_the_stuck_job(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        CreditHold::query()->update(['expires_at' => now()->subMinute()]);

        $this->reconcile();

        $user->refresh();
        $this->assertSame(5, $user->reveal_monthly_credits);
        $this->assertSame('released', CreditHold::firstOrFail()->status);

        $job = EmailScraperJob::firstOrFail();
        $this->assertSame('failed', $job->status);
        $this->assertSame('timed out waiting for enrichment', $job->error_message);
    }

    public function test_reconcile_keeps_a_fresh_pending_hold(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $this->reconcile();

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits);
        $this->assertSame('held', CreditHold::firstOrFail()->status);
        $this->assertSame('pending', EmailScraperJob::firstOrFail()->status);
    }

    public function test_reconcile_releases_when_a_completed_job_still_has_no_value(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);
        EmailScraperJob::query()->update(['status' => 'completed']); // no email written

        $this->reconcile();

        $user->refresh();
        $this->assertSame(5, $user->reveal_monthly_credits);
        $this->assertSame('released', CreditHold::firstOrFail()->status);
        $this->assertSame(0, RevealedContact::count());
    }

    public function test_finalize_after_server_capture_charges_nothing_and_returns_the_value(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);
        $person->update(['email' => json_encode(['found@acme.com'])]);
        EmailScraperJob::query()->update(['status' => 'completed']);

        $this->reconcile();

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $this->authHeaders($user))
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Contact already revealed.')
            ->assertJsonPath('value', json_encode(['found@acme.com']));

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits);
        $this->assertSame(1, RevealedContact::count());
    }

    // ---- U7: CreditService::hold() fails loudly on misuse -------------------

    public function test_hold_rejects_a_non_reveal_wallet(): void
    {
        $user = $this->makeUser(5);

        $this->expectException(\InvalidArgumentException::class);

        app(\App\Services\CreditService::class)->hold(
            $user->id, 1, 'bad wallet', null, null, null, 'bogus'
        );
    }

    public function test_hold_requires_one_wallet_to_cover_the_cost(): void
    {
        $user = $this->makeUser(1, 1); // 1 monthly + 1 topup, cost 2

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('covered by one wallet');

        app(\App\Services\CreditService::class)->hold(
            $user->id, 2, 'split wallet', null, null, null, 'reveal'
        );
    }

    public function test_hold_uses_the_topup_wallet_when_monthly_is_empty(): void
    {
        $user = $this->makeUser(0, 3);

        $hold = app(\App\Services\CreditService::class)->hold(
            $user->id, 1, 'topup hold', null, null, null, 'reveal'
        );

        $this->assertSame('topup', $hold->source);
        $this->assertSame(2, (int) $user->fresh()->reveal_topup_credits);
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);
    }

    // ---- U9: only insufficient-credit failures map to 403 --------------------

    public function test_discovery_rethrows_unrelated_runtime_exceptions(): void
    {
        $this->app->instance(\App\Services\CreditService::class, new class extends \App\Services\CreditService {
            public function hold(int $userId, int $cost, string $description, ?string $referenceId = null, ?\Illuminate\Database\Eloquent\Model $holdable = null, ?\Illuminate\Support\Carbon $expiresAt = null, string $wallet = 'reveal', ?string $ledgerType = null): \App\Models\CreditHold
            {
                throw new \RuntimeException('boom: unrelated failure');
            }
        });

        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(500);
    }

    // ---- R4/R5: zero-credit users can still read / capture / retry ----------

    public function test_zero_credit_user_can_reread_an_already_revealed_contact(): void
    {
        $user = $this->makeUser(1);
        $person = $this->makePerson(json_encode(['john@acme.com']));

        $this->reveal($user, $person)->assertStatus(200); // spends the only credit
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);

        $this->reveal($user, $person)->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Contact already revealed.')
            ->assertJsonPath('value', json_encode(['john@acme.com']));

        $this->assertSame(1, RevealedContact::count());
    }

    public function test_zero_credit_user_can_capture_an_active_hold(): void
    {
        $user = $this->makeUser(1);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202); // 1 credit held -> balance 0
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);

        $person->update(['email' => json_encode(['found@acme.com'])]);
        EmailScraperJob::query()->update(['status' => 'completed']);

        $this->reveal($user, $person)->assertStatus(200)->assertJsonPath('status', 'success');

        $this->assertSame('captured', CreditHold::firstOrFail()->status);
        $this->assertSame(1, RevealedContact::count());
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);
    }

    public function test_zero_credit_retry_returns_the_existing_in_flight_job(): void
    {
        $user = $this->makeUser(1);
        $person = $this->makePerson();

        $jobUuid = $this->reveal($user, $person)->assertStatus(202)->json('jobUuid');
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);

        $this->reveal($user, $person)->assertStatus(202)
            ->assertJsonPath('jobUuid', $jobUuid)
            ->assertJsonPath('message', 'Job already in progress.');

        $this->assertSame(1, EmailScraperJob::count());
        $this->assertSame(1, CreditHold::count());
    }

    // ---- R3: reconciler isolation + priority --------------------------------

    public function test_reconcile_continues_after_one_failing_hold(): void
    {
        $user = $this->makeUser(10);
        $p1 = $this->makePerson();
        $p2 = $this->makePerson();

        $this->reveal($user, $p1)->assertStatus(202);
        $this->reveal($user, $p2)->assertStatus(202);
        EmailScraperJob::query()->update(['status' => 'failed']);

        // First releaseHold call throws; the second must still reconcile.
        $this->app->instance(\App\Services\CreditService::class, new class extends \App\Services\CreditService {
            private int $calls = 0;

            public function releaseHold(\App\Models\CreditHold $hold, string $reason): ?\App\Models\CreditTransaction
            {
                $this->calls++;

                if ($this->calls === 1) {
                    throw new \RuntimeException('boom: first hold fails');
                }

                return parent::releaseHold($hold, $reason);
            }
        });

        $this->artisan('email-scraper:reconcile')->assertExitCode(0);

        $this->assertSame(1, CreditHold::where('status', 'released')->count());
        $this->assertSame(1, CreditHold::where('status', 'held')->count());
    }

    public function test_reconcile_prioritizes_terminal_jobs_over_fresh_pending_holds(): void
    {
        $user = $this->makeUser(10);
        $pFresh = $this->makePerson();
        $pDone = $this->makePerson();

        $this->reveal($user, $pFresh)->assertStatus(202); // hold id 1, job pending
        $this->reveal($user, $pDone)->assertStatus(202);  // hold id 2, job failed

        EmailScraperJob::where('search_params->person_id', $pDone->id)->update(['status' => 'failed']);

        $this->artisan('email-scraper:reconcile', ['--limit' => 1])->assertExitCode(0);

        $doneJob = EmailScraperJob::where('search_params->person_id', $pDone->id)->firstOrFail();
        $freshJob = EmailScraperJob::where('search_params->person_id', $pFresh->id)->firstOrFail();

        $this->assertSame('released', CreditHold::where('holdable_id', $doneJob->id)->value('status'));
        $this->assertSame('held', CreditHold::where('holdable_id', $freshJob->id)->value('status'));
    }

    public function test_a_second_user_with_a_hold_on_the_shared_job_can_poll_progress(): void
    {
        $a = $this->makeUser(1);
        $b = $this->makeUser(1);
        $c = $this->makeUser(1);
        $person = $this->makePerson();

        $this->reveal($a, $person)->assertStatus(202);
        \Illuminate\Support\Facades\Auth::guard('sanctum')->forgetUser();
        $this->reveal($b, $person)->assertStatus(202);

        $job = EmailScraperJob::firstOrFail();
        $uri = "/api/emailscraper/jobs/{$job->job_uuid}/progress";

        // Owner (A) -> 200.
        $this->getJson($uri, $this->authHeaders($a))->assertOk()->assertJsonPath('success', true);

        // B holds a credit on the shared job (not the owner) -> 200.
        \Illuminate\Support\Facades\Auth::guard('sanctum')->forgetUser();
        $this->getJson($uri, $this->authHeaders($b))->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'pending');

        // C has no hold and does not own the job -> 404.
        \Illuminate\Support\Facades\Auth::guard('sanctum')->forgetUser();
        $this->getJson($uri, $this->authHeaders($c))->assertStatus(404);

        // "Any status": after the hold is released B can still poll.
        EmailScraperJob::query()->update(['status' => 'failed', 'progress' => 100]);
        $this->reconcile();
        $this->assertSame('released', CreditHold::where('user_id', $b->id)->firstOrFail()->status);

        \Illuminate\Support\Facades\Auth::guard('sanctum')->forgetUser();
        $this->getJson($uri, $this->authHeaders($b))->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'failed');
    }

    public function test_two_users_share_one_open_job_and_each_gets_their_own_hold(): void
    {
        $a = $this->makeUser(1);
        $b = $this->makeUser(1);
        $person = $this->makePerson();

        $this->reveal($a, $person)->assertStatus(202);
        \Illuminate\Support\Facades\Auth::guard('sanctum')->forgetUser();
        $this->reveal($b, $person)->assertStatus(202);

        $this->assertSame(1, EmailScraperJob::count(), 'one open job for the person/type');
        $this->assertSame(2, CreditHold::count(), 'one hold per user on the same job');
        $this->assertSame(0, (int) $a->fresh()->reveal_monthly_credits);
        $this->assertSame(0, (int) $b->fresh()->reveal_monthly_credits);

        // A third call by user A is idempotent (no extra hold).
        $this->reveal($a, $person)->assertStatus(202);
        $this->assertSame(2, CreditHold::count());

        // Worker finishes: both holds are captured, both users get a reveal.
        $person->update(['email' => 'found@example.com']);
        EmailScraperJob::query()->update(['status' => 'completed', 'progress' => 100, 'completed_at' => now()]);

        $this->reconcile();

        $this->assertSame('captured', CreditHold::where('user_id', $a->id)->firstOrFail()->status);
        $this->assertSame('captured', CreditHold::where('user_id', $b->id)->firstOrFail()->status);
        $this->assertSame(2, RevealedContact::count());
        $this->assertSame(0, (int) $a->fresh()->reveal_monthly_credits);
        $this->assertSame(0, (int) $b->fresh()->reveal_monthly_credits);
    }

    public function test_two_users_shared_job_failure_releases_each_hold_once(): void
    {
        $a = $this->makeUser(1);
        $b = $this->makeUser(1);
        $person = $this->makePerson();

        $this->reveal($a, $person)->assertStatus(202);
        \Illuminate\Support\Facades\Auth::guard('sanctum')->forgetUser();
        $this->reveal($b, $person)->assertStatus(202);

        EmailScraperJob::query()->update(['status' => 'failed', 'progress' => 100]);

        $this->reconcile();

        $this->assertSame('released', CreditHold::where('user_id', $a->id)->firstOrFail()->status);
        $this->assertSame('released', CreditHold::where('user_id', $b->id)->firstOrFail()->status);
        $this->assertSame(1, (int) $a->fresh()->reveal_monthly_credits);
        $this->assertSame(1, (int) $b->fresh()->reveal_monthly_credits);
        $this->assertSame(0, RevealedContact::count());
    }

    public function test_queued_job_keeps_the_queued_ttl_and_survives_past_fifteen_minutes(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $hold = CreditHold::firstOrFail();
        $this->assertTrue($hold->expires_at->between(now()->addMinutes(59), now()->addMinutes(61)));

        // Past the old 15-minute window, still inside the queued TTL.
        $this->travel(30)->minutes();
        $this->reconcile();

        $this->assertSame('held', $hold->fresh()->status);
        $this->assertSame('pending', EmailScraperJob::firstOrFail()->status);
        $this->assertSame(4, (int) $user->fresh()->reveal_monthly_credits);

        // Past the queued TTL.
        $this->travel(31)->minutes();
        $this->reconcile();

        $this->assertSame('released', $hold->fresh()->status);
        $this->assertSame('failed', EmailScraperJob::firstOrFail()->status);
        $this->assertSame(5, (int) $user->fresh()->reveal_monthly_credits);
    }

    public function test_processing_job_uses_the_running_lease_not_the_queued_ttl(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $job = EmailScraperJob::firstOrFail();
        $hold = CreditHold::firstOrFail();

        // The worker picked the job up; the queued TTL already elapsed.
        $job->update(['status' => 'processing', 'progress' => 50]);
        $hold->update(['expires_at' => now()->subMinute()]);

        $this->reconcile();

        // Still running: the queued expiry no longer kills it; the lease starts now.
        $job->refresh();
        $this->assertSame('processing', $job->status);
        $this->assertSame('held', $hold->fresh()->status);
        $this->assertNotNull($job->started_at, 'reconciler stamps started_at on first sight');
        $started = $job->started_at->copy();

        // A second pass does not restart the lease.
        $this->travel(4)->minutes();
        $this->reconcile();

        $this->assertTrue($job->fresh()->started_at->eq($started));
        $this->assertSame('held', $hold->fresh()->status);

        // Lease expired (10 min without a touch).
        $this->travel(7)->minutes();
        $this->reconcile();

        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertSame('timed out waiting for enrichment', $job->error_message);
        $this->assertSame('released', $hold->fresh()->status);
        $this->assertSame(5, (int) $user->fresh()->reveal_monthly_credits);
    }

    public function test_a_job_that_completes_after_its_hold_was_released_is_logged_once(): void
    {
        Log::spy();

        $user = $this->makeUser(1);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $job = EmailScraperJob::firstOrFail();
        $hold = CreditHold::firstOrFail();

        $this->travel(61)->minutes();
        $this->reconcile();

        $this->assertSame('released', $hold->fresh()->status);
        $this->assertSame('failed', $job->fresh()->status);

        // The external worker finishes late.
        $this->travel(2)->minutes();
        $person->update(['email' => 'late@example.com']);
        $job->update(['status' => 'completed', 'progress' => 100, 'completed_at' => now()]);

        $this->reconcile();
        $this->reconcile();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => $message === 'reveal job completed after hold release')
            ->once();

        // Still refunded, no reveal written.
        $this->assertSame(1, (int) $user->fresh()->reveal_monthly_credits);
        $this->assertSame(0, RevealedContact::count());
    }

    public function test_a_cache_failure_in_the_completed_after_release_scan_does_not_abort_the_reconcile(): void
    {
        $user = $this->makeUser(1);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $job = EmailScraperJob::firstOrFail();
        $hold = CreditHold::firstOrFail();

        $this->travel(61)->minutes();
        $this->reconcile();

        $this->assertSame('released', $hold->fresh()->status);

        $this->travel(2)->minutes();
        $person->update(['email' => 'late@example.com']);
        $job->update(['status' => 'completed', 'progress' => 100, 'completed_at' => now()]);

        Cache::shouldReceive('add')->andThrow(new \RuntimeException('cache store down'));

        // The scan is best-effort: a broken cache must not fail the command.
        $this->artisan('email-scraper:reconcile')->assertExitCode(0);
    }

    public function test_end_to_end_late_completion_after_lease_timeout_keeps_the_refund_and_logs(): void
    {
        Log::spy();

        $user = $this->makeUser(1);
        $person = $this->makePerson();

        $this->reveal($user, $person)->assertStatus(202);

        $job = EmailScraperJob::firstOrFail();
        $hold = CreditHold::firstOrFail();

        DB::table('leads')->insert([
            'linkedin_slug' => $person->id,
            'linkedin_url' => 'https://www.linkedin.com/in/late-completion',
        ]);

        // Real worker: claims the job, then spends 3 s in the provider call.
        $child = $this->spawnWorkerChild(3.0, 3600.0);

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            if (EmailScraperJob::find($job->id)->status === 'processing') {
                break;
            }
            usleep(100_000);
        }
        $this->assertSame('processing', EmailScraperJob::find($job->id)->status, 'worker did not claim the job');

        // Simulate a worker that stopped heartbeating 11 minutes ago.
        DB::table('email_scraper_jobs')->where('id', $job->id)->update([
            'started_at' => now()->subMinutes(11),
            'updated_at' => now()->subMinutes(11),
        ]);

        $this->reconcile(); // running lease expired -> job failed + hold released

        $this->assertSame('failed', EmailScraperJob::find($job->id)->status);
        $this->assertSame('released', $hold->fresh()->status);
        $this->assertSame(1, (int) $user->fresh()->reveal_monthly_credits, 'refunded on timeout');

        // The in-flight worker finishes late.
        $this->waitForChild($child, 20);

        $job->refresh();
        $this->assertSame('completed', $job->status, 'late worker wrote completed');
        $this->assertNotNull($job->completed_at, 'worker must stamp completed_at');
        $this->assertSame(1, (int) $user->fresh()->reveal_monthly_credits, 'refund stands');
        $this->assertSame(0, RevealedContact::count(), 'value never revealed free');

        // The next reconcile surfaces the late completion exactly once.
        $this->reconcile();
        $this->reconcile();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => $message === 'reveal job completed after hold release')
            ->once();
    }
}
