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
        Schema::create('email_scraper_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('job_uuid')->unique();
            
            // Foreign key to user table (assumes standard bigInteger 'id' on users table)
            $table->foreignId('user_id')
                  ->constrained()
                  ->onDelete('cascade');
                  
            $table->string('status')->default('pending'); // pending, processing, completed, failed
            $table->integer('progress')->default(0);
            $table->text('error_message')->nullable();
            
            // Store target parameters (person_id, first_name, last_name, target_type) cleanly as JSON
            $table->json('search_params')->nullable();
            
            $table->string('search_type')->default('contact_enrichment');
            $table->string('match_type'); // email, phone
            
            // Precise operational tracking timestamps
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps(); // creates created_at and updated_at

            // Index optimizations for fast polling lookups
            $table->index(['job_uuid', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_scraper_jobs');
    }
};