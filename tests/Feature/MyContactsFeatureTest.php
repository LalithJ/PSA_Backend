<?php

namespace Tests\Feature;

use App\Models\MyContact;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MyContactsFeatureTest extends TestCase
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

        foreach (['my_contacts', 'people', 'personal_access_tokens', 'users'] as $t) {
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
            $t->string('id')->primary();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('company')->nullable();
            $t->string('position')->nullable();
            $t->string('location')->nullable();
            $t->string('avatar_url')->nullable();
            $t->string('linkedin_url')->nullable();
            $t->timestamps();
        });

        Schema::create('my_contacts', function ($t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('person_id');
            $t->string('source')->default('manual');
            $t->boolean('is_revealed')->default(false);
            $t->timestamp('revealed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('revealed_contacts', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('person_id');
            $t->string('type');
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
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
        ]);
    }

    private function makePerson(string $id, string $firstName, string $lastName): Person
    {
        return Person::create([
            'id' => $id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => strtolower($firstName) . '@acme.com',
            'phone' => '+1 555 0100',
            'company' => 'Acme Ltd',
            'position' => 'Marketing Director',
            'location' => 'Colombo',
        ]);
    }

    private function attach(User $user, Person $person, array $types = ['email', 'phone'], ?\DateTimeInterface $at = null): void
    {
        $contact = MyContact::create([
            'user_id' => $user->id,
            'person_id' => $person->id,
            'source' => 'reveal',
            'is_revealed' => !empty($types),
            'revealed_at' => !empty($types) ? now() : null,
        ]);

        if ($at !== null) {
            // Make ordering deterministic (same-second inserts tie on created_at).
            MyContact::where('id', $contact->id)->update(['created_at' => $at, 'updated_at' => $at]);
        }

        foreach ($types as $type) {
            \Illuminate\Support\Facades\DB::table('revealed_contacts')->insert([
                'user_id' => $user->id,
                'person_id' => $person->id,
                'type' => $type,
                'created_at' => now(),
                'updated_at' => now(),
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

    public function test_my_contacts_lists_only_own_contacts_with_person_details(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $p1 = $this->makePerson('person-a', 'John', 'Smith');
        $p2 = $this->makePerson('person-b', 'Jane', 'Doe');
        $this->attach($user, $p1, ['email', 'phone'], now());
        $this->attach($user, $p2, ['email', 'phone'], now()->subMinute());
        // Another user's contact must NOT leak.
        $p3 = $this->makePerson('person-c', 'Hacker', 'Person');
        $this->attach($other, $p3);

        $this->getJson('/api/my-contacts', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(2, 'contacts')
            ->assertJsonPath('contacts.0.person.name', 'John Smith')
            ->assertJsonPath('contacts.1.person.name', 'Jane Doe')
            ->assertJsonPath('contacts.0.person.company', 'Acme Ltd')
            ->assertJsonPath('contacts.0.is_revealed', true)
            ->assertJsonPath('contacts.0.revealed.email', true)
            ->assertJsonPath('contacts.0.revealed.phone', true);
    }

    public function test_my_contacts_exposes_per_type_reveal_status(): void
    {
        $user = $this->makeUser();
        // Email only revealed.
        $p1 = $this->makePerson('person-a', 'John', 'Smith');
        $this->attach($user, $p1, ['email'], now());
        // Phone only revealed.
        $p2 = $this->makePerson('person-b', 'Jane', 'Doe');
        $this->attach($user, $p2, ['phone'], now()->subMinute());

        $this->getJson('/api/my-contacts', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonPath('contacts.0.person.name', 'John Smith')
            ->assertJsonPath('contacts.0.revealed.email', true)
            ->assertJsonPath('contacts.0.revealed.phone', false)
            ->assertJsonPath('contacts.1.person.name', 'Jane Doe')
            ->assertJsonPath('contacts.1.revealed.email', false)
            ->assertJsonPath('contacts.1.revealed.phone', true);
    }

    public function test_my_contacts_never_exposes_unrevealed_contact_values(): void
    {
        $user = $this->makeUser();

        // Email revealed, phone NOT revealed -> only email is returned.
        $p1 = $this->makePerson('person-a', 'John', 'Smith');
        $this->attach($user, $p1, ['email'], now());

        // Phone revealed, email NOT revealed -> only phone is returned.
        $p2 = $this->makePerson('person-b', 'Jane', 'Doe');
        $this->attach($user, $p2, ['phone'], now()->subMinute());

        $this->getJson('/api/my-contacts', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonPath('contacts.0.person.email', 'john@acme.com')
            ->assertJsonPath('contacts.0.person.phone', null)
            ->assertJsonPath('contacts.1.person.email', null)
            ->assertJsonPath('contacts.1.person.phone', '+1 555 0100');
    }

    public function test_my_contacts_empty_for_user_with_none(): void
    {
        $user = $this->makeUser();

        $this->getJson('/api/my-contacts', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(0, 'contacts');
    }
}
