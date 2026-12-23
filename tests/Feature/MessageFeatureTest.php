<?php

namespace Tests\Feature;

use App\Contracts\AIProvider;
use App\Models\GeneratedMessage;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tests for the AI message feature. Runs on sqlite :memory:.
 *
 * The app's production migrations use MySQL-specific raw ALTER statements, so
 * we build only the tables this feature touches here (instead of
 * RefreshDatabase over the full migration set). This keeps the tests
 * runnable on sqlite without touching production migrations.
 */
class MessageFeatureTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    // The sqlite :memory: DB is recreated for each test; we build the schema we
    // need in setUp rather than running the MySQL-specific production migrations.
    protected function refreshDatabase(): void
    {
        // no-op: schema is created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The in-memory sqlite connection persists across tests in a process, so
        // drop any tables left by a previous test, then rebuild the schema fresh
        // (production migrations are MySQL-specific and can't run on sqlite).
        foreach (['education', 'experience', 'generated_messages', 'revealed_contacts', 'my_contacts', 'credit_transactions', 'personal_access_tokens', 'people', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        // Minimal schema for the tables the feature touches.
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            // AI generation credit wallet (mirrors reveal wallet)
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamp('ai_gen_last_reset_at')->nullable();
            $t->timestamps();
        });

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('monthly_search_limit')->default(0);
            $t->integer('ai_gen_limit')->default(0);
            $t->decimal('price', 8, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('people', function ($t) {
            $t->uuid('id')->primary();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('email')->nullable();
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
            $t->foreign('person_id')->references('id')->on('people')->onDelete('cascade');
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
            $t->foreign('person_id')->references('id')->on('people')->onDelete('cascade');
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

        Schema::create('my_contacts', function ($t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->uuid('person_id');
            $t->string('source')->default('manual');
            $t->boolean('is_revealed')->default(false);
            $t->timestamp('revealed_at')->nullable();
            $t->timestamps();
            $t->foreign('person_id')->references('id')->on('people')->onDelete('cascade');
        });

        Schema::create('revealed_contacts', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->uuid('person_id');
            $t->string('type');
            $t->unsignedBigInteger('credit_transaction_id')->nullable();
            $t->timestamps();
            $t->foreign('person_id')->references('id')->on('people')->onDelete('cascade');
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
            $t->foreign('contact_id')->references('id')->on('people')->onDelete('cascade');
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

        // Override the real AI provider with a controllable fake for every test.
        $this->app->instance(AIProvider::class, new class implements AIProvider {
            public bool $fail = false;

            public function generate(string $systemInstructions, string $userPrompt): array
            {
                if ($this->fail) {
                    throw new \RuntimeException('provider down');
                }

                return [
                    'subject' => 'A wholesale opportunity for Acme',
                    'body' => "Hi!\n\nTest body.",
                    'provider' => 'fake',
                    'model' => 'fake-model',
                    'raw' => [],
                ];
            }
        });
    }

    // ---- helpers -----------------------------------------------------------

    private function makeUser(int $monthly = 10, int $topup = 0, int $aiMonthly = 10, int $aiTopup = 0): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'reveal_monthly_credits' => $monthly,
            'reveal_topup_credits' => $topup,
            'ai_gen_monthly_credits' => $aiMonthly,
            'ai_gen_topup_credits' => $aiTopup,
        ]);
    }

    private function makePerson(string $emails = '["john@acme.com","john@acme.co.uk"]'): Person
    {
        return Person::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'first_name' => 'John',
            'last_name' => 'Smith',
            'email' => $emails,
            'company' => 'Acme Ltd',
            'position' => 'Marketing Director',
            'skills' => ['Digital Marketing', 'SEO', 'Lead Generation'],
        ]);
    }

    private function attachContact(User $user, Person $person, bool $revealed = true): void
    {
        DB::table('my_contacts')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $user->id,
            'person_id' => $person->id,
            'source' => 'reveal',
            'is_revealed' => $revealed,
            'revealed_at' => $revealed ? now() : null,
        ]);

        if ($revealed) {
            DB::table('revealed_contacts')->insert([
                'user_id' => $user->id,
                'person_id' => $person->id,
                'type' => 'email',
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

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'john@acme.com',
            'instruction' => 'Introduce our soap products and ask about wholesale distribution.',
            'tone' => 'professional',
            'length' => 'short',
            'personalization_mode' => 'manual',
            'context' => [
                'current_position' => true,
                'skills' => ['SEO', 'Lead Generation'],
            ],
        ], $overrides);
    }

    // ---- tests -------------------------------------------------------------

    public function test_context_available_for_accessible_contact_regardless_of_reveal(): void
    {
        $user = $this->makeUser();
        // Contact exists (reachable via search) but is NOT in the user's
        // my_contacts (i.e. not revealed). The composer must still load.
        $person = $this->makePerson();

        $this->getJson("/api/people/{$person->id}/message-context", $this->authHeaders($user))
            ->assertOk()
            ->assertJsonPath('emails', [])
            ->assertJsonPath('can_enter_custom_email', true)
            ->assertJsonPath('contact.id', $person->id);
    }

    public function test_context_exposes_revealed_emails_and_personalization(): void
    {
        $user = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        $this->getJson("/api/people/{$person->id}/message-context", $this->authHeaders($user))
            ->assertOk()
            ->assertJsonPath('emails', ['john@acme.com', 'john@acme.co.uk'])
            ->assertJsonPath('personalization.skills', ['Digital Marketing', 'SEO', 'Lead Generation'])
            ->assertJsonPath('contact.name', 'John Smith');
    }

    public function test_unrevealed_contact_exposes_no_emails(): void
    {
        $user = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($user, $person, false);

        $this->getJson("/api/people/{$person->id}/message-context", $this->authHeaders($user))
            ->assertOk()
            ->assertJsonPath('emails', [])
            ->assertJsonPath('can_enter_custom_email', true);
    }

    public function test_generation_allowed_for_accessible_contact_and_message_still_isolated(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($owner, $person, true);

        // The contact is reachable via search (the app's access model), so any
        // authenticated user may generate for it regardless of reveal.
        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(),
            $this->authHeaders($other),
        )->assertStatus(201);

        // Per-message isolation still holds: the message belongs to $other.
        // $other sees their own message; $owner does NOT (never exposed cross-user).
        $this->actingAs($other)->getJson("/api/generated-messages")->assertOk()->assertJsonCount(1, 'messages');
        $this->actingAs($owner)->getJson("/api/generated-messages")->assertOk()->assertJsonCount(0, 'messages');
    }

    public function test_custom_email_accepted_even_if_not_in_contact_record(): void
    {
        $user = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        // A syntactically valid address is accepted as a custom target even
        // though it does not appear in the contact's stored email array.
        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(['email' => 'custom@elsewhere.com']),
            $this->authHeaders($user)
        )->assertStatus(201)
            ->assertJsonPath('message.email', 'custom@elsewhere.com');
    }

    public function test_unrevealed_contact_can_generate_with_custom_email(): void
    {
        $user = $this->makeUser();
        // Person has emails, but the user has NOT revealed them for this contact.
        $person = $this->makePerson();
        $this->attachContact($user, $person, false);

        // Email reveal is optional for the AI feature: a custom address works.
        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(['email' => 'custom@unrevealed.com']),
            $this->authHeaders($user)
        )->assertStatus(201);
    }

    public function test_invalid_email_format_rejected(): void
    {
        $user = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(['email' => 'not-an-email']),
            $this->authHeaders($user)
        )->assertStatus(422);
    }

    public function test_skill_not_in_profile_rejected(): void
    {
        $user = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(['context' => ['skills' => ['Not A Real Skill']]]),
            $this->authHeaders($user)
        )->assertStatus(422);
    }

    public function test_successful_generation_deducts_one_ai_gen_credit_and_persists(): void
    {
        // Reveal wallet has credits; AI-gen wallet has none by default in this test.
        $user = $this->makeUser(monthly: 5, topup: 3, aiMonthly: 0, aiTopup: 0);
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        // With no AI-gen credits, generation is denied and reveal credits are untouched.
        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(),
            $this->authHeaders($user)
        )->assertStatus(403)
            ->assertJsonPath('message', 'Insufficient AI generation credits. Please top up.')
            ->assertJsonPath('system', 'ai_gen')
            ->assertJsonPath('required', 1)
            ->assertJsonPath('current', 0);

        $user->refresh();
        $this->assertSame(5, $user->reveal_monthly_credits, 'Reveal credits must not be touched by AI generation.');
        $this->assertSame(3, $user->reveal_topup_credits);
        $this->assertDatabaseCount('generated_messages', 0);
        $this->assertDatabaseCount('credit_transactions', 0);

        // Give the user AI-gen credits and verify a successful generation deducts from the AI wallet.
        $user->update(['ai_gen_monthly_credits' => 5, 'ai_gen_topup_credits' => 3]);

        $response = $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(),
            $this->authHeaders($user)
        );

        $response->assertStatus(201)
            ->assertJsonPath('credits.remaining', 7)
            ->assertJsonPath('message.subject', 'A wholesale opportunity for Acme');

        $this->assertDatabaseHas('generated_messages', [
            'user_id' => $user->id,
            'contact_id' => $person->id,
            'email' => 'john@acme.com',
            'personalization_mode' => 'manual',
        ]);

        // ai_gen_monthly_credits consumed first: 5 -> 4
        $user->refresh();
        $this->assertSame(4, $user->ai_gen_monthly_credits);
        $this->assertSame(3, $user->ai_gen_topup_credits);

        // Reveal wallet is completely untouched.
        $this->assertSame(5, $user->reveal_monthly_credits);
        $this->assertSame(3, $user->reveal_topup_credits);

        // ledger row linked to the generated message
        $message = GeneratedMessage::first();
        $this->assertNotNull($message->credit_transaction_id);
        $this->assertDatabaseHas('credit_transactions', [
            'id' => $message->credit_transaction_id,
            'type' => 'ai_gen_credit_deduction',
            'amount' => -1,
            'reference_id' => (string) $message->id,
        ]);
    }

    public function test_ai_gen_topup_consumed_after_monthly_exhausted(): void
    {
        $user = $this->makeUser(aiMonthly: 0, aiTopup: 3);
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(),
            $this->authHeaders($user)
        )->assertStatus(201)
            ->assertJsonPath('credits.remaining', 2);

        $user->refresh();
        $this->assertSame(0, $user->ai_gen_monthly_credits);
        $this->assertSame(2, $user->ai_gen_topup_credits);
    }

    public function test_insufficient_ai_gen_credits_returns_403_no_record(): void
    {
        $user = $this->makeUser(aiMonthly: 0, aiTopup: 0);
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(),
            $this->authHeaders($user)
        )->assertStatus(403)
            ->assertJsonPath('message', 'Insufficient AI generation credits. Please top up.')
            ->assertJsonPath('system', 'ai_gen')
            ->assertJsonPath('required', 1)
            ->assertJsonPath('current', 0);

        $this->assertDatabaseCount('generated_messages', 0);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_failed_generation_does_not_consume_credit(): void
    {
        $user = $this->makeUser(aiMonthly: 2);
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        // Make the fake provider fail.
        $this->app->make(AIProvider::class)->fail = true;

        $this->postJson(
            "/api/people/{$person->id}/generate-message",
            $this->validPayload(),
            $this->authHeaders($user)
        )->assertStatus(422);

        $user->refresh();
        $this->assertSame(2, $user->ai_gen_monthly_credits, 'Failed generation must not spend a credit.');
        $this->assertDatabaseCount('generated_messages', 0);

        // Reserve-first: the hold is taken before the provider call and released
        // on failure -> a deduction + a matching refund, net zero.
        $this->assertSame(1, \App\Models\CreditTransaction::where('type', 'ai_gen_credit_deduction')->count());
        $this->assertSame(1, \App\Models\CreditTransaction::where('type', 'ai_gen_credit_refund')->count());
        $this->assertSame('released', \App\Models\CreditHold::firstOrFail()->status);
    }

    public function test_history_scoped_to_user_and_contact(): void
    {
        $user = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        $this->postJson("/api/people/{$person->id}/generate-message", $this->validPayload(), $this->authHeaders($user))->assertStatus(201);
        $this->postJson("/api/people/{$person->id}/generate-message", $this->validPayload(), $this->authHeaders($user))->assertStatus(201);

        $this->getJson("/api/people/{$person->id}/generated-messages", $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(2, 'messages');
    }

    public function test_index_lists_all_own_messages_across_contacts(): void
    {
        $user = $this->makeUser();
        $personA = $this->makePerson();
        $personB = $this->makePerson('["other@acme.com"]');
        $this->attachContact($user, $personA, true);
        $this->attachContact($user, $personB, true);

        $this->postJson("/api/people/{$personA->id}/generate-message", $this->validPayload(), $this->authHeaders($user))->assertStatus(201);
        $this->postJson("/api/people/{$personB->id}/generate-message", $this->validPayload(['email' => 'other@acme.com']), $this->authHeaders($user))->assertStatus(201);

        $this->getJson("/api/generated-messages", $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.contact.name', 'John Smith');
    }

    public function test_index_never_exposes_another_users_messages(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($owner, $person, true);

        $this->actingAs($owner)->postJson("/api/people/{$person->id}/generate-message", $this->validPayload())->assertStatus(201);

        // The other user must see zero messages.
        $this->actingAs($other)->getJson("/api/generated-messages")
            ->assertOk()
            ->assertJsonCount(0, 'messages');
    }

    public function test_cannot_access_another_users_message(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $person = $this->makePerson();
        $this->attachContact($owner, $person, true);

        $this->actingAs($owner)->postJson("/api/people/{$person->id}/generate-message", $this->validPayload())->assertStatus(201);
        $message = GeneratedMessage::first();

        $this->actingAs($other)->getJson("/api/generated-messages/{$message->id}")->assertStatus(403);
        $this->actingAs($other)->patchJson(
            "/api/generated-messages/{$message->id}",
            ['body' => 'hacked'],
        )->assertStatus(403);
    }

    public function test_update_edits_subject_and_body_without_new_credit(): void
    {
        $user = $this->makeUser(aiMonthly: 3);
        $person = $this->makePerson();
        $this->attachContact($user, $person, true);

        $this->postJson("/api/people/{$person->id}/generate-message", $this->validPayload(), $this->authHeaders($user))->assertStatus(201);
        $message = GeneratedMessage::first();
        $user->refresh();
        $creditsBefore = $user->ai_gen_monthly_credits; // 2 after one generation

        $this->patchJson(
            "/api/generated-messages/{$message->id}",
            ['subject' => 'Edited subject', 'body' => 'Edited body'],
            $this->authHeaders($user)
        )->assertOk()
            ->assertJsonPath('subject', 'Edited subject')
            ->assertJsonPath('body', 'Edited body');

        $user->refresh();
        $this->assertSame($creditsBefore, $user->ai_gen_monthly_credits, 'Editing must not consume credits.');
        $this->assertDatabaseCount('credit_transactions', 1);
    }
}
