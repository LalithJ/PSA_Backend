<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Services\PromotedDataImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PromotedDataImporterTest extends TestCase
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

        foreach (['people', 'publications', 'social_profiles', 'experience'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('people', function ($t) {
            $t->string('id')->primary();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('company')->nullable();
            $t->string('position')->nullable();
            $t->string('location')->nullable();
            $t->string('linkedin_url')->nullable();
            $t->string('avatar_url')->nullable();
            $t->text('bio')->nullable();
            $t->json('skills')->nullable();
            $t->timestamp('last_updated')->nullable();
            $t->string('country_code', 8)->nullable();
            $t->integer('connections')->nullable();
            $t->integer('followers')->nullable();
            $t->boolean('influencer')->default(false);
            $t->timestamps();
        });

        Schema::create('publications', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('title', 500)->nullable();
            $t->string('subtitle', 500)->nullable();
            $t->string('date', 100)->nullable();
            $t->timestamps();
        });

        Schema::create('social_profiles', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('platform')->nullable();
            $t->string('url')->nullable();
            $t->string('username')->nullable();
            $t->timestamps();
        });

        Schema::create('experience', function ($t) {
            $t->string('id')->primary();
            $t->string('person_id');
            $t->string('company')->nullable();
            $t->string('position')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->text('description')->nullable();
            $t->boolean('current')->default(false);
            $t->timestamps();
        });
    }

    public function test_free_text_date_columns_are_preserved_and_social_profiles_are_mapped(): void
    {
        $importer = new PromotedDataImporter();

        $ok = $importer->importPayload([
            'people' => ['id' => 'p-1', 'first_name' => 'Jane', 'last_name' => 'Doe'],
            'publications' => [[
                'id' => 'pub-1',
                'person_id' => 'p-1',
                'title' => 'A paper',
                'date' => 'Jan 2024',
            ]],
            'social_profiles' => [[
                'id' => 'sp-1',
                'person_id' => 'p-1',
                'platform' => 'linkedin',
                'url' => 'https://linkedin.com/in/jane-doe',
                'username' => 'jane-doe',
            ]],
            'experience' => [[
                'id' => 'exp-1',
                'person_id' => 'p-1',
                'company' => 'Acme',
                'position' => 'Engineer',
                'start_date' => '2020',
            ]],
        ]);

        $this->assertTrue($ok);

        // Free-text publication date is NOT nulled or rewritten.
        $this->assertDatabaseHas('publications', ['id' => 'pub-1', 'date' => 'Jan 2024']);

        // social_profiles is now mapped.
        $this->assertDatabaseHas('social_profiles', [
            'id' => 'sp-1',
            'platform' => 'linkedin',
            'url' => 'https://linkedin.com/in/jane-doe',
        ]);

        // Real date-cast columns are still normalised.
        $this->assertDatabaseHas('experience', ['id' => 'exp-1', 'start_date' => '2020-01-01']);
    }

    public function test_batch_with_a_duplicate_linkedin_record_counts_the_existing_person_as_present(): void
    {
        Person::create([
            'id' => 'existing-1', 'first_name' => 'Old', 'last_name' => 'Person',
            'linkedin_url' => 'https://linkedin.com/in/dup',
        ]);

        $importer = new PromotedDataImporter();
        $imported = $importer->importResults([
            ['promoted_data' => ['people' => ['id' => 'new-dup', 'first_name' => 'Dup', 'last_name' => 'Person', 'linkedin_url' => 'https://linkedin.com/in/dup']]],
            ['promoted_data' => ['people' => ['id' => 'p-a', 'first_name' => 'Alice', 'last_name' => 'A']]],
            ['promoted_data' => ['people' => ['id' => 'p-b', 'first_name' => 'Bob', 'last_name' => 'B']]],
        ]);

        $this->assertSame(3, $imported, 'existing person counts as present; two new ones imported');
        $this->assertDatabaseHas('people', ['id' => 'p-a']);
        $this->assertDatabaseHas('people', ['id' => 'p-b']);
        $this->assertDatabaseMissing('people', ['id' => 'new-dup']);
        $this->assertSame(3, Person::count());
        $this->assertSame('Old', Person::find('existing-1')->first_name, 'existing row is not clobbered');
    }

    public function test_a_batch_of_only_existing_people_still_counts_as_present(): void
    {
        Person::create(['id' => 'existing-a', 'first_name' => 'A', 'last_name' => 'A', 'linkedin_url' => 'https://linkedin.com/in/a']);
        Person::create(['id' => 'existing-b', 'first_name' => 'B', 'last_name' => 'B', 'linkedin_url' => 'https://linkedin.com/in/b']);

        $imported = (new PromotedDataImporter())->importResults([
            ['promoted_data' => ['people' => ['id' => 'new-a', 'first_name' => 'A', 'last_name' => 'A', 'linkedin_url' => 'https://linkedin.com/in/a']]],
            ['promoted_data' => ['people' => ['id' => 'new-b', 'first_name' => 'B', 'last_name' => 'B', 'linkedin_url' => 'https://linkedin.com/in/b']]],
        ]);

        $this->assertSame(2, $imported, 'every record is an existing person -> present, not 0');
        $this->assertSame(2, Person::count());
    }

    public function test_records_missing_required_name_fields_are_skipped(): void
    {
        $importer = new PromotedDataImporter();
        $imported = $importer->importResults([
            ['promoted_data' => ['people' => ['id' => 'p-no-first', 'last_name' => 'Only']]],
            ['promoted_data' => ['people' => ['id' => 'p-ok', 'first_name' => 'Ok', 'last_name' => 'Person']]],
        ]);

        $this->assertSame(1, $imported);
        $this->assertDatabaseMissing('people', ['id' => 'p-no-first']);
        $this->assertDatabaseHas('people', ['id' => 'p-ok']);
    }

    public function test_non_null_email_and_phone_are_not_overwritten_with_null(): void
    {
        Person::create([
            'id' => 'p-1', 'first_name' => 'Jane', 'last_name' => 'Doe',
            'email' => 'jane@example.com', 'phone' => '+123',
        ]);

        $ok = (new PromotedDataImporter())->importPayload([
            'people' => ['id' => 'p-1', 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => null, 'phone' => ''],
        ]);

        $this->assertTrue($ok);
        $person = Person::find('p-1');
        $this->assertSame('jane@example.com', $person->email);
        $this->assertSame('+123', $person->phone);
    }
}
