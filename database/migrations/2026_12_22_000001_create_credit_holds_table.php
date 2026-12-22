<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two-phase credit reservation (hold -> capture | release) for reveal credits.
 *
 * A hold is created atomically with a background enrichment job
 * (email_scraper_jobs): the credit leaves the wallet immediately (ledger
 * `reveal_credit_deduction`, reference_id = job_uuid) and is either:
 *   - captured  : the enrichment produced a value -> the reveal is finalized
 *                 server-side, no wallet movement (the deduction stands);
 *   - released  : the job failed / timed out / found nothing -> the amount is
 *                 refunded to the SAME wallet it came from (ledger
 *                 `reveal_credit_refund`, reference_id = job_uuid).
 *
 * `source` records which wallet paid the hold so the refund cannot drift to
 * the other wallet (monthly credits reset every billing cycle).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('wallet', 16)->default('reveal');
            $table->enum('source', ['monthly', 'topup']);
            $table->integer('amount');
            $table->enum('status', ['held', 'captured', 'released'])->default('held');
            $table->morphs('holdable');
            $table->string('reference_id')->nullable();
            $table->string('description')->nullable();
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->unsignedBigInteger('release_transaction_id')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_holds');
    }
};
