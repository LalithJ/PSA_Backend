<?php

namespace Tests\Feature;

use App\Models\CreditHold;
use App\Models\EmailScraperJob;
use App\Models\Person;
use App\Models\RevealedContact;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Real-parallelism checks (Task 1 follow-up C): each request/command runs in
 * its OWN PHP process against the same MySQL test DB, so the DB row locks are
 * actually exercised (the sequential PHPUnit client cannot do that).
 */
class RevealConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
    }

    private function user(int $credits = 1): User
    {
        return User::create([
            'name' => 'Par',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'reveal_monthly_credits' => $credits,
        ]);
    }

    private function person(?string $email = null): Person
    {
        return Person::create([
            'id' => (string) Str::uuid(),
            'first_name' => 'Par',
            'last_name' => 'Contact',
            'email' => $email,
        ]);
    }

    private function headers(User $u): array
    {
        return [
            'Authorization' => 'Bearer ' . $u->createToken('t')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    /**
     * Child scripts are generated into the system temp dir at runtime so the
     * repo carries no helper entry points (and nothing can clean them away).
     */
    private function childScript(string $kind): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psb_child_' . $kind . '.php';

        $base = var_export(base_path(), true);

        if ($kind === 'http') {
            $body = <<<PHP
<?php
require {$base} . '/vendor/autoload.php';
\$app = require {$base} . '/bootstrap/app.php';
[\$s, \$method, \$uri, \$token, \$body, \$startAt] = array_pad(\$argv, 6, '');
if (\$startAt !== '') { \$w = ((float) \$startAt) - microtime(true); if (\$w > 0) { usleep((int) (\$w * 1_000_000)); } }
\$kernel = \$app->make(Illuminate\\Contracts\\Http\\Kernel::class);
\$request = Illuminate\\Http\\Request::create(\$uri, strtoupper(\$method), [], [], [], [
    'HTTP_AUTHORIZATION' => 'Bearer ' . \$token,
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
], \$body);
try {
    \$response = \$kernel->handle(\$request);
    echo json_encode(['status' => \$response->getStatusCode(), 'body' => \$response->getContent(), 'pid' => getmypid()]);
    \$kernel->terminate(\$request, \$response);
} catch (Throwable \$e) {
    echo json_encode(['status' => 0, 'error' => get_class(\$e) . ': ' . \$e->getMessage()]);
}
PHP;
        } else {
            $body = <<<PHP
<?php
require {$base} . '/vendor/autoload.php';
\$app = require {$base} . '/bootstrap/app.php';
[, \$command, \$startAt] = array_pad(\$argv, 3, '');
if (\$startAt !== '') { \$w = ((float) \$startAt) - microtime(true); if (\$w > 0) { usleep((int) (\$w * 1_000_000)); } }
\$kernel = \$app->make(Illuminate\\Contracts\\Console\\Kernel::class);
\$kernel->bootstrap();
try {
    \$exit = Illuminate\\Support\\Facades\\Artisan::call(\$command);
    echo json_encode(['exit' => \$exit, 'out' => Illuminate\\Support\\Facades\\Artisan::output(), 'pid' => getmypid()]);
} catch (Throwable \$e) {
    echo json_encode(['exit' => -1, 'error' => get_class(\$e) . ': ' . \$e->getMessage()]);
}
PHP;
        }

        file_put_contents($path, $body);

        return $path;
    }

    /**
     * Spawn N PHP child processes that all dispatch at the same wall-clock
     * instant and return the decoded JSON each one printed.
     */
    private function spawnParallel(array $specs): array
    {
        $startAt = microtime(true) + 1.5;

        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'people_search_gui_test',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ]);

        $procs = [];
        $pipes = [];

        foreach ($specs as $i => $spec) {
            if ($spec['kind'] === 'http') {
                $cmd = [
                    PHP_BINARY,
                    $this->childScript('http'),
                    $spec['method'] ?? 'POST',
                    $spec['uri'],
                    $spec['token'],
                    json_encode($spec['body'] ?? []),
                    (string) $startAt,
                ];
            } else {
                $cmd = [
                    PHP_BINARY,
                    $this->childScript('artisan'),
                    $spec['command'],
                    (string) $startAt,
                ];
            }

            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), $env);
        }

        $out = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipes[$i][1]);
            $stderr = stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            proc_close($proc);
            $out[$i] = json_decode(trim((string) $stdout), true) ?? ['status' => 0, 'raw' => $stdout, 'stderr' => $stderr];
        }

        return $out;
    }

    public function test_parallel_20_discovery_requests_at_one_credit_create_one_job_and_one_hold(): void
    {
        $user = $this->user(1);
        $person = $this->person();
        $token = $user->createToken('t')->plainTextToken;

        $specs = [];
        for ($i = 0; $i < 20; $i++) {
            $specs[] = ['kind' => 'http', 'uri' => "/api/people/{$person->id}/reveal", 'token' => $token, 'body' => ['type' => 'email']];
        }

        $results = $this->spawnParallel($specs);

        $statuses = array_count_values(array_map(fn ($r) => (string) ($r['status'] ?? '?'), $results));

        // Exactly one request wins the hold; the other 19 must NOT create a job
        // and must not fail with a 500 (either 202 "already in progress").
        $this->assertSame(1, EmailScraperJob::count(), 'jobs=' . EmailScraperJob::count() . ' holds=' . CreditHold::count() . ' credits=' . (int) $user->fresh()->reveal_monthly_credits . ' statuses=' . json_encode($statuses) . ' bodies=' . json_encode(array_slice(array_map(fn ($r) => $r['body'] ?? $r, $results), 0, 3)));
        $this->assertSame(1, CreditHold::count());
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);
        $this->assertSame(['202' => 20], $statuses, 'every request must be 202 (already in progress) statuses=' . json_encode($statuses) . ' non202=' . json_encode(array_values(array_filter($results, fn ($r) => (string) ($r['status'] ?? '?') !== '202'))));
        $this->assertArrayNotHasKey('0', $statuses, 'child process crashed: ' . json_encode($results));

        // These are real OS processes, not sequential calls in one PHP process.
        $pids = array_map(fn ($r) => (int) ($r['pid'] ?? 0), $results);
        $this->assertCount(20, array_unique($pids), 'expected 20 distinct child PIDs, got ' . json_encode($pids));
        $this->assertNotContains(getmypid(), $pids, 'children must not be the test process itself');
    }

    public function test_parallel_20_different_contacts_at_one_credit_yield_one_job_one_hold_and_19_forbidden(): void
    {
        $user = $this->user(1);
        $token = $user->createToken('t')->plainTextToken;

        $specs = [];
        for ($i = 0; $i < 20; $i++) {
            $person = $this->person();
            $specs[] = ['kind' => 'http', 'uri' => "/api/people/{$person->id}/reveal", 'token' => $token, 'body' => ['type' => 'email']];
        }

        $results = $this->spawnParallel($specs);

        $statuses = array_count_values(array_map(fn ($r) => (string) ($r['status'] ?? '?'), $results));

        // One credit buys one hold: exactly one contact wins 202, the other 19
        // get 403 (insufficient credits) - no extra job, no extra hold.
        $this->assertSame(1, EmailScraperJob::count(), 'jobs=' . EmailScraperJob::count() . ' holds=' . CreditHold::count() . ' statuses=' . json_encode($statuses));
        $this->assertSame(1, CreditHold::count());
        $this->assertSame(0, (int) $user->fresh()->reveal_monthly_credits);
        $this->assertSame(1, $statuses['202'] ?? 0, 'statuses=' . json_encode($statuses));
        $this->assertSame(19, $statuses['403'] ?? 0, 'statuses=' . json_encode($statuses));
        $this->assertArrayNotHasKey('0', $statuses, 'child process crashed: ' . json_encode($results));

        $pids = array_map(fn ($r) => (int) ($r['pid'] ?? 0), $results);
        $this->assertCount(20, array_unique($pids), 'expected 20 distinct child PIDs');
    }

    public function test_parallel_capture_vs_release_on_the_same_hold_never_double_credits(): void
    {
        $user = $this->user(1);
        $person = $this->person();
        $token = $user->createToken('t')->plainTextToken;

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $this->headers($user))->assertStatus(202);

        $job = EmailScraperJob::firstOrFail();
        $hold = CreditHold::firstOrFail();

        // The worker finished with a value (so a reveal would capture) but the
        // job is marked failed (so the reconciler would release) — force the race.
        $person->update(['email' => 'found@example.com']);
        $job->update(['status' => 'failed', 'progress' => 100]);

        $results = $this->spawnParallel([
            ['kind' => 'http', 'uri' => "/api/people/{$person->id}/reveal", 'token' => $token, 'body' => ['type' => 'email']],
            ['kind' => 'artisan', 'command' => 'email-scraper:reconcile'],
        ]);

        $hold->refresh();
        $reveals = RevealedContact::count();
        $credits = (int) $user->fresh()->reveal_monthly_credits;

        $this->assertArrayNotHasKey('error', $results[0]);
        $this->assertArrayNotHasKey('error', $results[1]);

        // The two sides ran in two distinct child processes (a real race, not sequential).
        $this->assertNotSame((int) ($results[0]['pid'] ?? 0), (int) ($results[1]['pid'] ?? 0), 'both sides must be separate processes');
        $this->assertNotSame(getmypid(), (int) ($results[0]['pid'] ?? 0));

        // Invariant: either captured (0 credits, 1 reveal) or released (1 credit,
        // 0 reveals) — never both, never neither.
        if ($hold->status === 'captured') {
            $this->assertSame(0, $credits, 'captured must keep the credit');
            $this->assertSame(1, $reveals, 'captured must write the reveal');
        } else {
            $this->assertSame('released', $hold->status);
            $this->assertSame(1, $credits, 'released must refund exactly once');
            $this->assertSame(0, $reveals, 'released must not write a reveal');
        }

        // Ledger symmetry: one deduction; a refund iff released.
        $refunds = \App\Models\CreditTransaction::where('type', 'reveal_credit_refund')->count();
        $this->assertSame($hold->status === 'released' ? 1 : 0, $refunds);
    }

    public function test_expected_behavior_direct_reveal_elsewhere_is_blocked_while_the_only_credit_is_held(): void
    {
        $user = $this->user(1);
        $a = $this->person();
        $b = $this->person('known@example.com');

        $this->postJson("/api/people/{$a->id}/reveal", ['type' => 'email'], $this->headers($user))->assertStatus(202);
        $this->postJson("/api/people/{$b->id}/reveal", ['type' => 'email'], $this->headers($user))
            ->assertStatus(403)
            ->assertJsonPath('system', 'reveal');

        $this->assertSame(0, RevealedContact::count());
    }
}



