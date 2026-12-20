<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Widen people.id (and the six child FK columns that reference it) to
 * VARCHAR(255), so LinkedIn-style slugs longer than the old 36-char UUID
 * ceiling can be stored without "Data too long for column 'id'".
 *
 * IMPORTANT:
 *  - Does NOT change any existing id values or transform data.
 *  - Preserves all six FK relationships (ON DELETE CASCADE, ON UPDATE NO ACTION).
 *  - Preserves NOT NULL, collation (utf8mb4_unicode_ci) and the FK columns'
 *    indexes. The parent people.id stays the PRIMARY KEY.
 */
return new class extends Migration
{
    /** @var array<string,string> table => FK column referencing people.id */
    private const CHILD_FKS = [
        'education'          => 'person_id',
        'experience'         => 'person_id',
        'social_profiles'    => 'person_id',
        'my_contacts'        => 'person_id',
        'revealed_contacts'  => 'person_id',
        'generated_messages' => 'contact_id',
    ];

    public function up(): void
    {
        // Drop FK checks so the multi-table ALTER is not evaluated mid-way.
        Schema::disableForeignKeyConstraints();

        try {
            // 1) Drop the six child FK constraints.
            foreach (self::CHILD_FKS as $table => $column) {
                Schema::table($table, function (Blueprint $table) use ($column) {
                    $table->dropForeign([$column]);
                });
            }

            // 2) Change the six child FK columns to VARCHAR(255).
            foreach (self::CHILD_FKS as $table => $column) {
                Schema::table($table, function (Blueprint $table) use ($column) {
                    $table->string($column, 255)->change();
                });
            }

            // 3) Change the parent people.id to VARCHAR(255).
            Schema::table('people', function (Blueprint $table) {
                $table->string('id', 255)->change();
            });

            // 4) Recreate the exact six FKs, preserving ON DELETE CASCADE
            //    (ON UPDATE stays NO ACTION, the server default).
            foreach (self::CHILD_FKS as $table => $column) {
                Schema::table($table, function (Blueprint $table) use ($column) {
                    $table->foreign($column)
                          ->references('id')
                          ->on('people')
                          ->cascadeOnDelete();
                });
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            // 1) Drop the six FK constraints.
            foreach (self::CHILD_FKS as $table => $column) {
                Schema::table($table, function (Blueprint $table) use ($column) {
                    $table->dropForeign([$column]);
                });
            }

            // 2) Restore child FK columns back to char(36).
            foreach (self::CHILD_FKS as $table => $column) {
                Schema::table($table, function (Blueprint $table) use ($column) {
                    $table->char($column, 36)->change();
                });
            }

            // 3) Restore people.id back to char(36).
            Schema::table('people', function (Blueprint $table) {
                $table->char('id', 36)->change();
            });

            // 4) Recreate the six FKs.
            foreach (self::CHILD_FKS as $table => $column) {
                Schema::table($table, function (Blueprint $table) use ($column) {
                    $table->foreign($column)
                          ->references('id')
                          ->on('people')
                          ->cascadeOnDelete();
                });
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
