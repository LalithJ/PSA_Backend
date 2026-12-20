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
        // Migration for scraper_jobs table - Ultra Simple
        Schema::create('scraper_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('job_uuid', 36)->unique();

            // Search criteria
            $table->string('name')->nullable();
            $table->string('title')->nullable();
            $table->string('company')->nullable();
            $table->string('location')->nullable();
            $table->enum('search_type', ['people', 'company'])->default('people');
            $table->json('search_params')->nullable();
            $table->enum('match_type', ['any', 'all', 'exact'])->default('all');

            // Status tracking
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->unsignedBigInteger('lead_id')->nullable();  // Will store the primary lead created
            $table->unsignedBigInteger('person_id')->nullable();
            $table->text('error_message')->nullable();
            $table->integer('progress')->default(0);
            $table->integer('retry_count')->default(0);

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('job_uuid');
            $table->index('status');
            $table->index('search_type');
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
