<?php

namespace Tests\Feature;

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
}
