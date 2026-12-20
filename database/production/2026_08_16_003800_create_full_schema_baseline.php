<?php
/**
 * FRESH SCHEMA BASELINE — full final LOCAL schema (29 tables).
 *
 * A clean, migration-history-free representation of the FINAL schema.
 * - FRESH installs (empty DB): run first (as migration #1) to create all tables.
 * - EXISTING production DB: do NOT run this; record it as the applied baseline after the
 *   alignment migration so Laravel starts fresh here. Guarded below: NO-OP if 'users' or
 *   'people' already exist — never drops/recreates existing tables (data-safe).
 *
 * FROZEN final vocabulary used throughout. leads.status is VARCHAR(50) NULL DEFAULT
 * 'pending' (open application-defined statuses; NOT an enum) exactly as production. people/
 * people.id + existing FK structure are represented as in final local; not modified by alignment.
 */
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') || Schema::hasTable('people')) { return; }

        Schema::create('cache', function (Blueprint $table) {
            $table->string('key',255);
            $table->mediumText('value');
            $table->integer('expiration');
            $table->primary(('key'));
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key',255);
            $table->string('owner',255);
            $table->integer('expiration');
            $table->primary(('key'));
        });

        Schema::create('contact_discovery_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->string('person_id',255);
            $table->unsignedBigInteger('user_id');
            $table->enum('type', ['email', 'phone']);
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['status', 'type'], 'contact_discovery_jobs_status_type_index');
            $table->index(['user_id'], 'contact_discovery_jobs_user_id_foreign');
            $table->primary(('id'));
            $table->unique(['person_id', 'type', 'status'], 'unique_active_discovery');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->unsignedBigInteger('user_id');
            $table->integer('amount');
            $table->enum('type', ['reveal_monthly_credit', 'reveal_topup_credit', 'reveal_credit_deduction', 'reveal_credit_refund', 'ai_gen_monthly_credit', 'ai_gen_topup_credit', 'ai_gen_credit_deduction', 'ai_gen_credit_refund']);
            $table->string('description',255)->nullable();
            $table->string('reference_id',255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['user_id', 'type'], 'credit_transactions_user_id_type_index');
            $table->primary(('id'));
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('education', function (Blueprint $table) {
            $table->char('id',36);
            $table->string('person_id',255);
            $table->string('institution',255);
            $table->string('degree',255);
            $table->string('field',255);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->decimal('gpa',3,2)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['person_id'], 'education_person_id_index');
            $table->primary(('id'));
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
        });

        Schema::create('email_scraper_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->char('job_uuid',36);
            $table->unsignedBigInteger('user_id');
            $table->string('status',255)->default('pending');
            $table->integer('progress')->default(0);
            $table->text('error_message')->nullable();
            $table->json('search_params')->nullable();
            $table->string('search_type',255)->default('contact_enrichment');
            $table->string('match_type',255);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['job_uuid'], 'email_scraper_jobs_job_uuid_unique');
            $table->index(['job_uuid', 'user_id'], 'email_scraper_jobs_job_uuid_user_id_index');
            $table->index(['user_id'], 'email_scraper_jobs_user_id_foreign');
            $table->primary(('id'));
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('experience', function (Blueprint $table) {
            $table->char('id',36);
            $table->string('person_id',255);
            $table->string('company',255);
            $table->string('position',255);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->text('description')->nullable();
            $table->boolean('current')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['person_id'], 'experience_person_id_index');
            $table->primary(('id'));
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
        });

        Schema::create('export_requests', function (Blueprint $table) {
            $table->char('id',36);
            $table->unsignedBigInteger('user_id');
            $table->char('search_id',36)->nullable();
            $table->enum('format', ['csv', 'pdf', 'excel']);
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->string('download_url',255)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['search_id'], 'export_requests_search_id_foreign');
            $table->index(['status'], 'export_requests_status_index');
            $table->index(['user_id'], 'export_requests_user_id_index');
            $table->primary(('id'));
            $table->foreign('search_id')->references('id')->on('search_history')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->string('uuid',255);
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->default('CURRENT_TIMESTAMP');
            $table->unique(['uuid'], 'failed_jobs_uuid_unique');
            $table->primary(('id'));
        });

        Schema::create('generated_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->unsignedBigInteger('user_id');
            $table->string('contact_id',255);
            $table->string('email',255)->nullable();
            $table->text('instruction');
            $table->string('tone',255)->nullable();
            $table->string('length',255)->nullable();
            $table->string('personalization_mode',255);
            $table->json('selected_context');
            $table->text('subject')->nullable();
            $table->longText('body');
            $table->string('provider',255)->nullable();
            $table->string('model',255)->nullable();
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['contact_id'], 'generated_messages_contact_id_foreign');
            $table->index(['credit_transaction_id'], 'generated_messages_credit_transaction_id_foreign');
            $table->index(['user_id', 'contact_id', 'created_at'], 'generated_messages_user_id_contact_id_created_at_index');
            $table->primary(('id'));
            $table->foreign('contact_id')->references('id')->on('people')->cascadeOnDelete();
            $table->foreign('credit_transaction_id')->references('id')->on('credit_transactions')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id',255);
            $table->string('name',255);
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
            $table->primary(('id'));
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->string('queue',255);
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
            $table->index(['queue'], 'jobs_queue_index');
            $table->primary(('id'));
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->string('job_uuid',36);
            $table->unsignedBigInteger('scraper_job_id')->nullable();
            $table->string('linkedin_url',255);
            $table->string('linkedin_slug',255)->nullable();
            $table->string('source_name',500)->nullable();
            $table->text('serp_image')->nullable();
            $table->string('apollo_id',100)->nullable();
            $table->json('full_data')->nullable();
            $table->json('skills_json')->nullable();
            $table->string('status',50)->nullable()->default('pending');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('last_enriched_at')->nullable();
            $table->integer('retry_count')->default(0);
            $table->index(['linkedin_slug'], 'idx_leads_slug');
            $table->index(['status'], 'idx_leads_status');
            $table->index(['status', 'retry_count'], 'idx_leads_status_retry');
            $table->index(['apollo_id'], 'leads_apollo_id_index');
            $table->index(['job_uuid'], 'leads_job_uuid_index');
            $table->index(['job_uuid', 'status'], 'leads_job_uuid_status_index');
            $table->index(['linkedin_slug'], 'leads_linkedin_slug_index');
            $table->index(['scraper_job_id'], 'leads_scraper_job_id_foreign');
            $table->index(['status'], 'leads_status_index');
            $table->primary(('linkedin_url'));
            $table->foreign('scraper_job_id')->references('id')->on('scraper_jobs')->nullOnDelete();
        });

        Schema::create('migrations', function (Blueprint $table) {
            $table->unsignedInteger('id');
            $table->string('migration',255);
            $table->integer('batch');
            $table->primary(('id'));
        });

        Schema::create('my_contacts', function (Blueprint $table) {
            $table->char('id',36);
            $table->unsignedBigInteger('user_id');
            $table->string('person_id',255);
            $table->enum('source', ['manual', 'reveal'])->default('manual');
            $table->boolean('is_revealed')->default(false);
            $table->timestamp('revealed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['person_id'], 'my_contacts_person_id_foreign');
            $table->unique(['user_id', 'person_id'], 'my_contacts_user_id_person_id_unique');
            $table->primary(('id'));
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email',255);
            $table->string('token',255);
            $table->timestamp('created_at')->nullable();
            $table->primary(('email'));
        });

        Schema::create('people', function (Blueprint $table) {
            $table->string('id',255);
            $table->string('first_name',255);
            $table->string('last_name',255);
            $table->text('email')->nullable();
            $table->string('phone',255)->nullable();
            $table->string('company',255)->nullable();
            $table->string('position',255)->nullable();
            $table->string('location',255)->nullable();
            $table->string('linkedin_url',255)->nullable();
            $table->string('avatar_url',255)->nullable();
            $table->text('bio')->nullable();
            $table->json('skills')->nullable();
            $table->timestamp('last_updated')->default('CURRENT_TIMESTAMP');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['company'], 'people_company_index');
            $table->index(['first_name', 'last_name'], 'people_first_name_last_name_index');
            $table->unique(['linkedin_url'], 'people_linkedin_url_unique');
            $table->index(['location'], 'people_location_index');
            $table->index(['position'], 'people_position_index');
            $table->primary(('id'));
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->string('tokenable_type',255);
            $table->unsignedBigInteger('tokenable_id');
            $table->text('name');
            $table->string('token',64);
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['expires_at'], 'personal_access_tokens_expires_at_index');
            $table->unique(['token'], 'personal_access_tokens_token_unique');
            $table->index(['tokenable_type', 'tokenable_id'], 'personal_access_tokens_tokenable_type_tokenable_id_index');
            $table->primary(('id'));
        });

        Schema::create('revealed_contacts', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->unsignedBigInteger('user_id');
            $table->string('person_id',255);
            $table->enum('type', ['email', 'phone']);
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary(('id'));
            $table->index(['credit_transaction_id'], 'revealed_contacts_credit_transaction_id_index');
            $table->index(['person_id'], 'revealed_contacts_person_id_foreign');
            $table->unique(['user_id', 'person_id', 'type'], 'revealed_contacts_user_id_person_id_type_unique');
            $table->foreign('credit_transaction_id')->references('id')->on('credit_transactions')->nullOnDelete();
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('scraper_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('job_uuid',36);
            $table->string('name',255)->nullable();
            $table->string('title',255)->nullable();
            $table->string('company',255)->nullable();
            $table->string('location',255)->nullable();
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
            $table->primary(('id'));
            $table->index(['job_uuid'], 'scraper_jobs_job_uuid_index');
            $table->unique(['job_uuid'], 'scraper_jobs_job_uuid_unique');
            $table->index(['search_type'], 'scraper_jobs_search_type_index');
            $table->index(['status'], 'scraper_jobs_status_index');
            $table->index(['user_id'], 'scraper_jobs_user_id_index');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('search_history', function (Blueprint $table) {
            $table->char('id',36);
            $table->unsignedBigInteger('user_id');
            $table->text('query')->nullable();
            $table->json('filters')->nullable();
            $table->integer('results_count')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['user_id', 'created_at'], 'idx_user_search_usage');
            $table->primary(('id'));
            $table->index(['created_at'], 'search_history_created_at_index');
            $table->index(['user_id'], 'search_history_user_id_index');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id',255);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip_address',45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
            $table->primary(('id'));
            $table->index(['last_activity'], 'sessions_last_activity_index');
            $table->index(['user_id'], 'sessions_user_id_index');
        });

        Schema::create('social_profiles', function (Blueprint $table) {
            $table->char('id',36);
            $table->string('person_id',255);
            $table->string('platform',255);
            $table->string('url',255);
            $table->string('username',255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary(('id'));
            $table->index(['person_id'], 'social_profiles_person_id_index');
            $table->index(['platform'], 'social_profiles_platform_index');
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
        });

        Schema::create('subscription_items', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->unsignedBigInteger('subscription_id');
            $table->string('stripe_id',255);
            $table->string('stripe_product',255);
            $table->string('stripe_price',255);
            $table->string('meter_id',255)->nullable();
            $table->integer('quantity')->nullable();
            $table->string('meter_event_name',255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary(('id'));
            $table->unique(['stripe_id'], 'subscription_items_stripe_id_unique');
            $table->index(['subscription_id', 'stripe_price'], 'subscription_items_subscription_id_stripe_price_index');
        });

        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->string('slug',255);
            $table->string('code',255)->nullable();
            $table->string('name',255);
            $table->integer('reveal_monthly_credits');
            $table->integer('monthly_search_limit');
            $table->unsignedInteger('daily_search_limit')->default(0);
            $table->unsignedInteger('max_results_per_query')->default(30);
            $table->unsignedInteger('ai_gen_limit')->default(0);
            $table->decimal('price',8,2);
            $table->decimal('annual_price',8,2)->default(0.00);
            $table->string('currency',3)->default('USD');
            $table->string('stripe_monthly_price_id',255)->nullable();
            $table->string('stripe_annual_price_id',255)->nullable();
            $table->string('stripe_product_id',255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('payment_gateway_required')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary(('id'));
            $table->unique(['slug'], 'subscription_plans_slug_unique');
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->unsignedBigInteger('user_id');
            $table->string('type',255);
            $table->string('stripe_id',255);
            $table->string('stripe_status',255);
            $table->string('stripe_price',255)->nullable();
            $table->integer('quantity')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary(('id'));
            $table->unique(['stripe_id'], 'subscriptions_stripe_id_unique');
            $table->index(['user_id', 'stripe_status'], 'subscriptions_user_id_stripe_status_index');
        });

        Schema::create('topup_packages', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->string('name',255);
            $table->integer('credits');
            $table->string('wallet',255)->default('reveal');
            $table->boolean('payment_gateway_required')->default(false);
            $table->decimal('price',8,2);
            $table->string('stripe_price_id',255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary(('id'));
        });

        Schema::create('user_profiles', function (Blueprint $table) {
            $table->char('id',36);
            $table->string('avatar_url',255)->nullable();
            $table->text('bio')->nullable();
            $table->string('phone',255)->nullable();
            $table->string('location',255)->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->primary(('id'));
            $table->index(['user_id'], 'user_profiles_user_id_foreign');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->unsignedBigInteger('id');
            $table->string('first_name',255)->nullable();
            $table->string('last_name',255)->nullable();
            $table->string('email',255);
            $table->integer('reveal_monthly_credits')->default(0);
            $table->integer('reveal_topup_credits')->default(0);
            $table->unsignedInteger('ai_gen_monthly_credits')->default(0);
            $table->unsignedInteger('ai_gen_topup_credits')->default(0);
            $table->timestamp('ai_gen_last_reset_at')->nullable();
            $table->timestamp('subscription_expires_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password',255);
            $table->string('remember_token',100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('last_credit_reset_at')->nullable();
            $table->unsignedBigInteger('subscription_plan_id');
            $table->string('stripe_id',255)->nullable();
            $table->string('pm_type',255)->nullable();
            $table->string('pm_last_four',4)->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->primary(('id'));
            $table->unique(['email'], 'users_email_unique');
            $table->index(['stripe_id'], 'users_stripe_id_index');
            $table->index(['subscription_plan_id'], 'users_subscription_plan_id_foreign');
            $table->foreign('subscription_plan_id')->references('id')->on('subscription_plans')->cascadeOnDelete();
        });

    }
    public function down(): void { /* no-op: data safety */ }
};
