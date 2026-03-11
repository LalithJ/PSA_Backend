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
        Schema::create('contact_discovery_jobs', function (Blueprint $table) {
            $table->id();
            // The person we are trying to find data for
            $table->string('person_id');

            // The user who requested the discovery
            $table->foreignId('user_id')->constrained()->onDelete('cascade');

            // Single column to handle different discovery tasks
            $table->enum('type', ['email', 'phone']);

            // Job lifecycle tracking for your Python crawlers
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');

            // Space for the crawler to report why a job failed (e.g., "No social profiles found")
            $table->text('error_message')->nullable();

            $table->timestamps();

            // Index for faster querying by your Python crawlers
            $table->index(['status', 'type']);

            // Unique constraint to prevent duplicate active jobs for the same target
            $table->unique(['person_id', 'type', 'status'], 'unique_active_discovery');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contact_discovery_jobs');
    }
};
