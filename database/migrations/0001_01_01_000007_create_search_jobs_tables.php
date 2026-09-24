<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L1a (Search-Jobs Step 1) — Laravel top-level search-job layer tables.
 *
 * Pure additions — nothing is routed to them yet. These tables live on the
 * Laravel DB (people_search_gui) alongside the existing scraper tables, and
 * store the USER-facing search-job layer that the standalone scraper API feeds
 * through promoted_data. Separated from the scraper-side scraper_jobs/leads
 * (which the dedicated scraper DB now owns).
 *
 * Note (2026-09-10 refreeze): search_provider_attempts is schema-shaped to
 * support provider fallback/chaining (sequence + per-attempt outcome/state),
 * but it is not wired up yet — Laravel layers L4/L5 are still pending.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A user-facing advanced-search job. Created on a NEW-identity people miss.
        Schema::create('search_jobs', function (Blueprint $table) {
            $table->char('uuid', 36)->primary();          // public UUID (shared with caller)
            $table->unsignedBigInteger('user_id');         // owner
            $table->string('name')->nullable();
            $table->string('title')->nullable();
            $table->string('company')->nullable();
            $table->string('location')->nullable();
            // Canonical criteria / identity of the search.
            $table->string('fingerprint', 64)->nullable();          // canonical criteria hash
            $table->string('active_fingerprint', 64)->nullable();   // active-search dedup
            $table->unique('active_fingerprint');                   // terminal -> NULL (releases slot)
            // Lifecycle.
            $table->enum('status', [
                'pending', 'running', 'succeeded', 'no_results',
                'failed', 'timed_out', 'cancelled', 'superseded',
            ])->default('pending');
            $table->smallInteger('progress')->default(0);
            $table->string('current_provider')->nullable();   // provider in flight
            $table->unsignedBigInteger('current_attempt_id')->nullable(); // -> search_provider_attempts.id
            $table->string('current_message')->nullable();
            $table->integer('result_count')->default(0);
            $table->string('search_type')->default('people');
            $table->json('search_params')->nullable();
            $table->text('error_summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['user_id', 'created_at'], 'search_jobs_user_created_index');
            $table->index(['status'], 'search_jobs_status_index');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        // One row per provider attempt/chain-link for a search_job.
        Schema::create('search_provider_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('search_job_uuid');                 // links to search_jobs.uuid
            $table->string('provider');                       // own_api | anysite | apollo | ...
            $table->unsignedSmallInteger('sequence')->default(1); // order in the attempt chain
            $table->string('status')->default('pending');     // pending|processing|completed|failed
            $table->string('outcome')->nullable();            // succeeded|no_results|failed_...
            $table->string('provider_reference')->nullable(); // scraper reference/job id
            $table->unique('provider_reference');
            $table->string('idempotency_key')->nullable();
            $table->unique('idempotency_key');
            $table->integer('progress')->default(0);
            $table->integer('usable_results_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['search_job_uuid', 'sequence'], 'spa_job_sequence_index');
            $table->index(['provider'], 'spa_provider_index');
            $table->index(['status'], 'spa_status_index');
            $table->foreign('search_job_uuid')->references('uuid')->on('search_jobs')->cascadeOnDelete();
        });

        // Users subscribing to (collaborating on) a search job. Job owner is user_id on search_jobs.
        Schema::create('search_job_subscribers', function (Blueprint $table) {
            $table->id();
            $table->uuid('search_job_uuid');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['search_job_uuid', 'user_id'], 'search_job_subscribers_unique');
            $table->foreign('search_job_uuid')->references('uuid')->on('search_jobs')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        // search_jobs.current_attempt_id FK declared after search_provider_attempts exists.
        Schema::table('search_jobs', function (Blueprint $table) {
            $table->foreign('current_attempt_id')->references('id')->on('search_provider_attempts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('search_jobs', function (Blueprint $table) {
            $table->dropForeign(['current_attempt_id']);
        });
        Schema::dropIfExists('search_job_subscribers');
        Schema::dropIfExists('search_provider_attempts');
        Schema::dropIfExists('search_jobs');
    }
};
