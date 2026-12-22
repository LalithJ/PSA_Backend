<?php

namespace Tests\Feature;

use App\Models\EmailScraperJob;
use App\Models\Person;
use App\Models\RevealedContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * N1: a JSON-encoded empty email ('[]', '""', 'null') or a whitespace phone
 * must NOT be treated as a revealable value (it used to charge 1 credit and
 * return '[]'). Such a person must enter the discovery flow instead.
 */
class ContactRevealEmptyValueTest extends TestCase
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
            'email_scraper_jobs', 'revealed_contacts', 'my_contacts',
            'credit_transactions', 'personal_access_tokens', 'people', 'users',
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
    }

    private function makeUser(int $credits = 5): User
    {
        return User::create([
            'name' => 'Reveal Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'reveal_monthly_credits' => $credits,
        ]);
    }

    private function makePerson(?string $email, ?string $phone): Person
    {
        return Person::create([
            'id' => (string) Str::uuid(),
            'first_name' => 'Empty',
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

    #[DataProvider('emptyEmails')]
    public function test_json_empty_email_enters_discovery_without_charging(?string $email): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson($email, null);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $this->authHeaders($user))
            ->assertStatus(202)
            ->assertJsonPath('type', 'scraper_triggered');

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'discovery holds 1 credit (nothing consumed yet)');
        $this->assertSame(0, RevealedContact::count());
        $this->assertSame(1, EmailScraperJob::count());
        $this->assertDatabaseHas('credit_holds', ['user_id' => $user->id, 'status' => 'held', 'amount' => 1]);
    }

    public static function emptyEmails(): array
    {
        return [
            'json empty array' => ['[]'],
            'empty json string' => ['""'],
            'json null literal' => ['null'],
            'whitespace only' => ['   '],
            'empty string' => [''],
            // F2: PHP's empty('0') is true, so the pre-N1 code sent this to
            // discovery; the new gate must keep that behaviour.
            'zero placeholder' => ['0'],
        ];
    }

    public function test_zero_phone_placeholder_enters_discovery_without_charging(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson(null, '0');

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'phone'], $this->authHeaders($user))
            ->assertStatus(202);

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'discovery holds 1 credit, nothing consumed');
        $this->assertSame(0, RevealedContact::count());
    }

    public function test_whitespace_phone_enters_discovery_without_charging(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson(null, '   ');

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'phone'], $this->authHeaders($user))
            ->assertStatus(202);

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'discovery holds 1 credit, nothing consumed');
        $this->assertSame(0, RevealedContact::count());
        $this->assertSame(1, EmailScraperJob::count());
    }

    /**
     * N12: a duplicate reveal returns the same shape as a fresh reveal
     * (status/value/message) and charges nothing.
     */
    public function test_duplicate_reveal_returns_the_standard_shape_without_charging(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson(json_encode(['john@acme.com']), null);
        $headers = $this->authHeaders($user);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)->assertStatus(200);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Contact already revealed.');

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'a duplicate reveal must not charge again');
        $this->assertSame(1, RevealedContact::count());
    }

    public function test_real_email_still_reveals_and_charges_one_credit(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson(json_encode(['john@acme.com']), null);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $this->authHeaders($user))
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits);
        $this->assertSame(1, RevealedContact::count());
        $this->assertSame(0, EmailScraperJob::count());
    }

    /**
     * Discovery -> finalize: the 202 job trigger itself charges nothing; once
     * the discovered email is on the person, the finalize reveal call charges
     * exactly one credit and records the ledger + reveal rows.
     */
    public function test_discovery_finalize_charges_one_credit_when_the_email_is_now_present(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson(null, null);
        $headers = $this->authHeaders($user);

        // 1. Discovery trigger: job created, no charge, no value returned.
        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)
            ->assertStatus(202)
            ->assertJsonPath('type', 'scraper_triggered')
            ->assertJsonMissingPath('value');

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'discovery trigger only holds 1 credit');
        $this->assertSame(0, RevealedContact::count());
        $this->assertSame(1, EmailScraperJob::count());

        // 2. The background scraper stores the found email on the person.
        $person->update(['email' => json_encode(['found@acme.com'])]);

        // 3. Finalize (same endpoint, now the value exists): charges one credit.
        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('value', json_encode(['found@acme.com']));

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'finalize captures the hold, no second charge');
        $this->assertSame(1, RevealedContact::count());
        $this->assertSame(1, EmailScraperJob::count(), 'finalize must not spawn a second job');
        // The reservation (hold) was written at discovery with the job_uuid as
        // its ledger reference; finalize captures it instead of charging again.
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'amount' => -1,
            'type' => 'reveal_credit_deduction',
            'reference_id' => EmailScraperJob::firstOrFail()->job_uuid,
        ]);
        $this->assertSame(1, \App\Models\CreditHold::where('status', 'captured')->count());
    }

    /**
     * A discovery job that found nothing (person still empty) must not charge
     * on the finalize call either; it re-enters discovery and returns 202.
     */
    public function test_finalize_with_still_empty_email_charges_nothing(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson(null, null);
        $headers = $this->authHeaders($user);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)->assertStatus(202);
        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)->assertStatus(202);

        $user->refresh();
        $this->assertSame(4, $user->reveal_monthly_credits, 'one hold only, nothing consumed');
        $this->assertSame(0, RevealedContact::count());
        $this->assertSame(1, EmailScraperJob::count(), 'the in-flight job is reused, not duplicated');
    }
}
