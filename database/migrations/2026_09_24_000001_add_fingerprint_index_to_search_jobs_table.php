<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permanent, all-status query dedup (owner rule 2026-09-24).
     *
     * `SearchJobService::createOrReuse()` now looks up an existing search_job by
     * `fingerprint` (ANY status) so a matching query is NEVER re-run. Previously
     * only `active_fingerprint` was queried (and that column already carries a
     * UNIQUE). `fingerprint` had no index, so this lookup would be a full table
     * scan; add the index here.
     *
     * The `active_fingerprint` column and its UNIQUE are UNCHANGED - they still
     * guard the in-flight insert race.
     */
    public function up(): void
    {
        Schema::table('search_jobs', function (Blueprint $table) {
            $table->index('fingerprint', 'search_jobs_fingerprint_index');
        });
    }

    public function down(): void
    {
        Schema::table('search_jobs', function (Blueprint $table) {
            $table->dropIndex('search_jobs_fingerprint_index');
        });
    }
};
