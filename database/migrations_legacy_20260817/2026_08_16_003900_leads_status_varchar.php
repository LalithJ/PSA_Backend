<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LOCAL CORRECTION — restore leads.status to match the VERIFIED production
 * structure: VARCHAR(50) NULL DEFAULT 'pending'.
 *
 * The local column was previously (and incorrectly) changed to an ENUM
 * ('pending','processing','completed','failed') NOT NULL. Production was
 * directly queried and confirmed to be VARCHAR(50) NULL DEFAULT 'pending',
 * holding legitimate application statuses such as 'enriched' and 'promoted'
 * that do NOT belong to that four-value enum.
 *
 * ENUM -> VARCHAR is lossless for existing enum member values (every member is a
 * valid string), so the 121 local 'completed' rows are preserved unchanged.
 * No status values are normalized, replaced, deleted, or truncated. Only the
 * column TYPE/nullability/default is corrected.
 *
 * Final structure: VARCHAR(50) NULL DEFAULT 'pending' (exactly production).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Preserve existing values: enum('completed'|...) -> varchar(50).
        DB::statement("ALTER TABLE leads MODIFY COLUMN status VARCHAR(50) NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        // Reversing to an enum is NOT done: it would re-impose a restriction that
        // production does not have and could fail if new non-enum statuses exist.
        // Intentionally a no-op to avoid re-introducing the incorrect schema.
    }
};
