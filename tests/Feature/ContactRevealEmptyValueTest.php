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
        $this->assertSame(5, $user->reveal_monthly_credits, 'no credit may be charged for an empty value');
        $this->assertSame(0, RevealedContact::count());
        $this->assertSame(1, EmailScraperJob::count());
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
        $this->assertSame(5, $user->reveal_monthly_credits);
        $this->assertSame(0, RevealedContact::count());
    }

    public function test_whitespace_phone_enters_discovery_without_charging(): void
    {
        $user = $this->makeUser(5);
        $person = $this->makePerson(null, '   ');

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'phone'], $this->authHeaders($user))
            ->assertStatus(202);

        $user->refresh();
        $this->assertSame(5, $user->reveal_monthly_credits);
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
}
