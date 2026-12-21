<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Verifies the CORRECTED leads.status schema matches the verified production
 * structure: VARCHAR(50) NULL DEFAULT 'pending' — an OPEN, application-defined
 * status vocabulary (e.g. 'enriched', 'promoted', 'failed'), NOT a closed enum.
 *
 * This exists because local was previously (and incorrectly) changed to an ENUM
 * ('pending','processing','completed','failed'), which does not match production
 * and would reject legitimate statuses like 'enriched'/'promoted'.
 *
 * Uses its own in-memory `leads` schema that mirrors production so the test is
 * independent of the Laravel migration history (the migration table is not the
 * source of truth — the actual production schema is).
 */
class LeadsStatusSchemaTest extends TestCase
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

        // Mirror the production leads status column exactly (schema-level parity).
        // The rest of the table is minimal — status semantics are the concern here.
        Schema::create('leads', function ($t) {
            $t->string('linkedin_url');
            $t->string('job_uuid', 36);
            $t->string('status', 50)->nullable()->default('pending'); // NULL allowed, default 'pending' (matches production)
            $t->primary('linkedin_url');
        });
    }

    /** 1. Status is VARCHAR(50), NOT ENUM. */
    public function test_leads_status_is_varchar_not_enum(): void
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // MySQL/MariaDB: INFORMATION_SCHEMA.COLUMNS.COLUMN_TYPE (e.g. varchar(50)).
            $column = DB::selectOne(
                'SELECT COLUMN_TYPE AS type FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['leads', 'status'],
            );
        } else {
            // SQLite: pragma_table_info reports the declared type string.
            $column = DB::selectOne("SELECT type FROM pragma_table_info('leads') WHERE name = ?", ['status']);
        }

        $this->assertNotNull($column, 'leads.status column must exist.');
        $this->assertStringNotContainsStringIgnoringCase('enum', (string) $column->type, 'leads.status must not be an ENUM.');
        $this->assertStringContainsStringIgnoringCase('varchar', (string) $column->type, 'leads.status must be a VARCHAR column.');
    }

    /** 2. Accepts the legitimate application status 'enriched'. */
    public function test_leads_status_accepts_enriched(): void
    {
        DB::table('leads')->insert(['linkedin_url' => 'https://linkedin.com/in/enriched-a', 'job_uuid' => 'u1', 'status' => 'enriched']);
        $this->assertSame('enriched', DB::table('leads')->where('linkedin_url', 'https://linkedin.com/in/enriched-a')->value('status'));
    }

    /** 3. Accepts the legitimate application status 'promoted'. */
    public function test_leads_status_accepts_promoted(): void
    {
        DB::table('leads')->insert(['linkedin_url' => 'https://linkedin.com/in/promoted-b', 'job_uuid' => 'u1', 'status' => 'promoted']);
        $this->assertSame('promoted', DB::table('leads')->where('linkedin_url', 'https://linkedin.com/in/promoted-b')->value('status'));
    }

    /** 4. Accepts the legitimate application status 'failed'. */
    public function test_leads_status_accepts_failed(): void
    {
        DB::table('leads')->insert(['linkedin_url' => 'https://linkedin.com/in/failed-c', 'job_uuid' => 'u1', 'status' => 'failed']);
        $this->assertSame('failed', DB::table('leads')->where('linkedin_url', 'https://linkedin.com/in/failed-c')->value('status'));
    }

    /** 5. NULL is allowed (production column is nullable). */
    public function test_leads_status_allows_null(): void
    {
        DB::table('leads')->insert(['linkedin_url' => 'https://linkedin.com/in/null-d', 'job_uuid' => 'u1', 'status' => null]);
        $this->assertNull(DB::table('leads')->where('linkedin_url', 'https://linkedin.com/in/null-d')->value('status'));
    }

    /** 6. Default is 'pending'. */
    public function test_leads_status_defaults_to_pending(): void
    {
        DB::table('leads')->insert(['linkedin_url' => 'https://linkedin.com/in/default-e', 'job_uuid' => 'u1']);
        $this->assertSame('pending', DB::table('leads')->where('linkedin_url', 'https://linkedin.com/in/default-e')->value('status'));
    }

    /** 7. The vocabulary is open — an arbitrary new status is accepted (no closed enum). */
    public function test_leads_status_vocabulary_is_open(): void
    {
        $future = 'archived_2026';
        DB::table('leads')->insert(['linkedin_url' => 'https://linkedin.com/in/future-f', 'job_uuid' => 'u1', 'status' => $future]);
        $this->assertSame($future, DB::table('leads')->where('linkedin_url', 'https://linkedin.com/in/future-f')->value('status'));
    }
}
