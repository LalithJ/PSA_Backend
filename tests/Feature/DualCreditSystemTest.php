<?php

namespace Tests\Feature;

use App\Contracts\AIProvider;
use App\Models\GeneratedMessage;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Proves the two independent credit systems (reveal + AI generation) coexist
 * and do not interfere, using the same sqlite :memory: schema approach as
 * MessageFeatureTest.
 */
class DualCreditSystemTest extends TestCase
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

        foreach (['education', 'experience', 'generated_messages', 'email_scraper_jobs', 'credit_holds', 'revealed_contacts', 'my_contacts', 'credit_transactions', 'personal_access_tokens', 'people', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->integer('reveal_monthly_credits')->default(0);   // reveal wallet
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);    // AI-gen wallet
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamp('ai_gen_last_reset_at')->nullable();
            $t->timestamp('subscription_expires_at')->nullable();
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

        Schema::create('revealed_contacts', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->uuid('person_id');
            $t->string('type');
            $t->unsignedBigInteger('credit_transaction_id')->nullable();
            $t->timestamps();
            $t->foreign('person_id')->references('id')->on('people')->onDelete('cascade');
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

        $this->app->instance(AIProvider::class, new class implements AIProvider {
            public function generate(string $systemInstructions, string $userPrompt): array
            {
                return [
                    'subject' => 'Test subject',
                    'body' => "Hi!\n\nTest body.",
                    'provider' => 'fake',
                    'model' => 'fake-model',
                    'raw' => [],
                ];
            }
        });
    }

    // ---- helpers -----------------------------------------------------------

    private function makeUser(int $monthly = 0, int $topup = 0, int $aiMonthly = 0, int $aiTopup = 0): User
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

    private function makePerson(string $email = 'john@acme.com'): Person
    {
        return Person::create([
            'id' => (string) Str::uuid(),
            'first_name' => 'John',
            'last_name' => 'Smith',
            'email' => json_encode([$email]),
            'phone' => '+1234567890',
            'company' => 'Acme Ltd',
            'position' => 'Marketing Director',
            'skills' => ['Digital Marketing', 'SEO'],
        ]);
    }

    private function authHeaders(User $user): array
    {
        return [
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    private function genPayload(): array
    {
        return [
            'email' => 'john@acme.com',
            'instruction' => 'Introduce our soap products and ask about wholesale distribution.',
            'tone' => 'professional',
            'length' => 'short',
            'personalization_mode' => 'manual',
            'context' => ['current_position' => true],
        ];
    }

    /**
     * Expiry gate: an expired subscription blocks reveal and AI generation.
     */
    public function test_expired_subscription_blocks_reveal_and_ai_generation(): void
    {
        $user = $this->makeUser(monthly: 5, topup: 3, aiMonthly: 100);
        $person = $this->makePerson();
        $user->update(['subscription_expires_at' => now()->subDays(5)]);
        $headers = $this->authHeaders($user);

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'subscription_expired');

        $this->postJson("/api/people/{$person->id}/generate-message", $this->genPayload(), $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'subscription_expired');

        $user->refresh();
        $this->assertSame(5, $user->reveal_monthly_credits, 'No reveal credit may be charged when expired.');
        $this->assertSame(100, $user->ai_gen_monthly_credits, 'No AI credit may be charged when expired.');
        $this->assertDatabaseCount('revealed_contacts', 0);
        $this->assertDatabaseCount('generated_messages', 0);
    }

    // ---- reveal credit system ----------------------------------------------

    public function test_reveal_deducts_from_reveal_wallet_and_ignores_ai_gen_wallet(): void
    {
        $user = $this->makeUser(monthly: 5, topup: 3, aiMonthly: 100);
        $person = $this->makePerson();

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $this->authHeaders($user))
            ->assertStatus(200);

        $user->refresh();
        // Reveal wallet consumed (monthly first), AI-gen wallet untouched.
        $this->assertSame(4, $user->reveal_monthly_credits);
        $this->assertSame(3, $user->reveal_topup_credits);
        $this->assertSame(100, $user->ai_gen_monthly_credits, 'AI-gen wallet must be untouched by reveal.');
        $this->assertSame(0, $user->ai_gen_topup_credits);

        // Ledger row is a reveal_credit_deduction.
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'reveal_credit_deduction',
            'amount' => -1,
        ]);
    }

    public function test_reveal_insufficient_uses_reveal_message_and_system(): void
    {
        $user = $this->makeUser(monthly: 0, topup: 0, aiMonthly: 100);
        $person = $this->makePerson();

        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Insufficient reveal credits. Please top up.')
            ->assertJsonPath('system', 'reveal')
            ->assertJsonPath('required', 1)
            ->assertJsonPath('current', 0);
    }

    // ---- AI-gen credit system ------------------------------------------------

    public function test_ai_generation_deducts_from_ai_gen_wallet_and_ignores_reveal_wallet(): void
    {
        $user = $this->makeUser(monthly: 100, topup: 100, aiMonthly: 5, aiTopup: 3);
        $person = $this->makePerson();

        $this->postJson("/api/people/{$person->id}/generate-message", $this->genPayload(), $this->authHeaders($user))
            ->assertStatus(201)
            ->assertJsonPath('credits.remaining', 7);

        $user->refresh();
        // AI-gen wallet consumed (monthly first), reveal wallet untouched.
        $this->assertSame(4, $user->ai_gen_monthly_credits);
        $this->assertSame(3, $user->ai_gen_topup_credits);
        $this->assertSame(100, $user->reveal_monthly_credits, 'Reveal wallet must be untouched by AI generation.');
        $this->assertSame(100, $user->reveal_topup_credits);

        // Ledger row is an ai_gen_credit_deduction.
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'ai_gen_credit_deduction',
            'amount' => -1,
        ]);
    }

    public function test_ai_generation_insufficient_uses_ai_gen_message_and_system(): void
    {
        $user = $this->makeUser(monthly: 100, topup: 100, aiMonthly: 0, aiTopup: 0);
        $person = $this->makePerson();

        $this->postJson("/api/people/{$person->id}/generate-message", $this->genPayload(), $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('message', 'Insufficient AI generation credits. Please top up.')
            ->assertJsonPath('system', 'ai_gen')
            ->assertJsonPath('required', 1)
            ->assertJsonPath('current', 0);
    }

    // ---- independence --------------------------------------------------------

    public function test_reveal_credits_cannot_pay_for_ai_generation(): void
    {
        $user = $this->makeUser(monthly: 50, topup: 0, aiMonthly: 0, aiTopup: 0);
        $person = $this->makePerson();

        // Plenty of reveal credits, zero AI-gen credits -> generation must fail.
        $this->postJson("/api/people/{$person->id}/generate-message", $this->genPayload(), $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('system', 'ai_gen');

        $user->refresh();
        $this->assertSame(50, $user->reveal_monthly_credits, 'Reveal credits must not be spent for AI generation.');
    }

    public function test_ai_gen_credits_cannot_pay_for_reveal(): void
    {
        $user = $this->makeUser(monthly: 0, topup: 0, aiMonthly: 50, aiTopup: 0);
        $person = $this->makePerson();

        // Plenty of AI-gen credits, zero reveal credits -> reveal must fail.
        $this->postJson("/api/people/{$person->id}/reveal", ['type' => 'email'], $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('system', 'reveal');

        $user->refresh();
        $this->assertSame(50, $user->ai_gen_monthly_credits, 'AI-gen credits must not be spent for reveal.');
    }

    public function test_user_relations_split_transactions_by_system(): void
    {
        $user = $this->makeUser(monthly: 5, aiMonthly: 5);
        $p1 = $this->makePerson();
        $p2 = $this->makePerson('other@acme.com');

        // One reveal + one AI generation.
        $this->postJson("/api/people/{$p1->id}/reveal", ['type' => 'email'], $this->authHeaders($user))->assertStatus(200);
        $this->postJson("/api/people/{$p2->id}/generate-message", $this->genPayload() + ['email' => 'other@acme.com'], $this->authHeaders($user))->assertStatus(201);

        $user->refresh();
        $revealTypes = $user->revealCreditTransactions()->pluck('type');
        $aiTypes = $user->aiGenCreditTransactions()->pluck('type');

        $this->assertTrue($revealTypes->contains('reveal_credit_deduction'), 'revealCreditTransactions should include reveal_credit_deduction.');
        $this->assertFalse($revealTypes->contains('ai_gen_credit_deduction'), 'revealCreditTransactions must not include ai_gen_credit_deduction.');

        $this->assertTrue($aiTypes->contains('ai_gen_credit_deduction'), 'aiGenCreditTransactions should include ai_gen_credit_deduction.');
        $this->assertFalse($aiTypes->contains('reveal_credit_deduction'), 'aiGenCreditTransactions must not include reveal_credit_deduction.');

        // Both share the same parent transaction table.
        $this->assertDatabaseCount('credit_transactions', 2);
        $this->assertSame(2, $user->creditTransactions()->count());
    }
}
