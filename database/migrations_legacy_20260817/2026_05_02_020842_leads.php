<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Migration for leads table
        Schema::create('leads', function (Blueprint $table) {
            $table->id();

            // Link to job - PRESERVES CONSISTENCY
            $table->string('job_uuid', 36);
            $table->unsignedBigInteger('scraper_job_id')->nullable();

            // LinkedIn data
            $table->string('linkedin_url', 500)->nullable();
            $table->string('linkedin_slug', 255)->nullable();
            $table->string('source_name', 500)->nullable();
            $table->text('serp_image')->nullable();

            // Apollo data
            $table->string('apollo_id', 100)->nullable();
            $table->json('full_data')->nullable();
            $table->json('skills_json')->nullable();

            // Status
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('last_enriched_at')->nullable();
            $table->integer('retry_count')->default(0);

            // Foreign keys
            $table->foreign('scraper_job_id')->references('id')->on('scraper_jobs')->onDelete('set null');

            // Indexes
            $table->index('job_uuid');
            $table->index('linkedin_slug');
            $table->index('apollo_id');
            $table->index('status');
            $table->index(['job_uuid', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
