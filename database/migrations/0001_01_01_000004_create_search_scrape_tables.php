<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {

        Schema::create('search_history', function (Blueprint $table) {
            $table->char('id', 36);
            $table->unsignedBigInteger('user_id');
            $table->text('query')->nullable();
            $table->json('filters')->nullable();
            $table->integer('results_count')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["user_id","created_at"], 'idx_user_search_usage');
            $table->index(["created_at"], 'search_history_created_at_index');
            $table->index(["user_id"], 'search_history_user_id_index');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('scraper_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('job_uuid', 36);
            $table->string('name')->nullable();
            $table->string('title')->nullable();
            $table->string('company')->nullable();
            $table->string('location')->nullable();
            $table->enum('search_type', ['people', 'company'])->default('people');
            $table->json('search_params')->nullable();
            $table->enum('match_type', ['any', 'all', 'exact'])->default('all');
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->text('error_message')->nullable();
            $table->integer('progress')->default(0);
            $table->integer('retry_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(["job_uuid"], 'scraper_jobs_job_uuid_index');
            $table->unique(["job_uuid"], 'scraper_jobs_job_uuid_unique');
            $table->index(["search_type"], 'scraper_jobs_search_type_index');
            $table->index(["status"], 'scraper_jobs_status_index');
            $table->index(["user_id"], 'scraper_jobs_user_id_index');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->string('job_uuid', 36);
            $table->unsignedBigInteger('scraper_job_id')->nullable();
            $table->string('linkedin_url');
            $table->string('linkedin_slug')->nullable();
            $table->string('source_name', 500)->nullable();
            $table->text('serp_image')->nullable();
            $table->string('apollo_id', 100)->nullable();
            $table->json('full_data')->nullable();
            $table->json('skills_json')->nullable();
            $table->string('status', 50)->nullable()->default('pending');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('last_enriched_at')->nullable();
            $table->integer('retry_count')->default(0);
            $table->primary('linkedin_url');
            $table->index(["linkedin_slug"], 'idx_leads_slug');
            $table->index(["status"], 'idx_leads_status');
            $table->index(["status","retry_count"], 'idx_leads_status_retry');
            $table->index(["apollo_id"], 'leads_apollo_id_index');
            $table->index(["job_uuid"], 'leads_job_uuid_index');
            $table->index(["job_uuid","status"], 'leads_job_uuid_status_index');
            $table->index(["linkedin_slug"], 'leads_linkedin_slug_index');
            $table->index(["status"], 'leads_status_index');
            $table->foreign('scraper_job_id')->references('id')->on('scraper_jobs')->nullOnDelete();
        });

        Schema::create('email_scraper_jobs', function (Blueprint $table) {
            $table->id();
            $table->char('job_uuid', 36);
            $table->unsignedBigInteger('user_id');
            $table->string('status')->default('pending');
            $table->integer('progress')->default(0);
            $table->text('error_message')->nullable();
            $table->json('search_params')->nullable();
            $table->string('search_type')->default('contact_enrichment');
            $table->string('match_type');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(["job_uuid"], 'email_scraper_jobs_job_uuid_unique');
            $table->index(["job_uuid","user_id"], 'email_scraper_jobs_job_uuid_user_id_index');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('contact_discovery_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('person_id');
            $table->unsignedBigInteger('user_id');
            $table->enum('type', ['email', 'phone']);
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(["status","type"], 'contact_discovery_jobs_status_type_index');
            $table->unique(["person_id","type","status"], 'unique_active_discovery');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('export_requests', function (Blueprint $table) {
            $table->char('id', 36);
            $table->unsignedBigInteger('user_id');
            $table->char('search_id', 36)->nullable();
            $table->enum('format', ['csv', 'pdf', 'excel']);
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->string('download_url')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["status"], 'export_requests_status_index');
            $table->index(["user_id"], 'export_requests_user_id_index');
            $table->foreign('search_id')->references('id')->on('search_history')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('export_requests');
        Schema::dropIfExists('contact_discovery_jobs');
        Schema::dropIfExists('email_scraper_jobs');
        Schema::dropIfExists('leads');
        Schema::dropIfExists('scraper_jobs');
        Schema::dropIfExists('search_history');
    }
};
