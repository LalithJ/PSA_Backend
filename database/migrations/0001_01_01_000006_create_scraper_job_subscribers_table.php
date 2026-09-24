<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Subscribers of a scraper job. Lets multiple users share the SAME scraper
     * job (fresh job_uuid) and all poll its progress, so an identical search
     * from another user does NOT create a duplicate job (no wasted Serper +
     * Bright Data points). scraper_jobs.user_id remains the owning user; this
     * pivot records every other user who is watching the same in-flight job.
     */
    public function up(): void
    {
        Schema::create('scraper_job_subscribers', function (Blueprint $table) {
            $table->id();
            $table->string('job_uuid', 36);
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['job_uuid', 'user_id'], 'scraper_job_subscribers_unique');
            $table->index(['user_id'], 'scraper_job_subscribers_user_id_index');

            $table->foreign('job_uuid')->references('job_uuid')->on('scraper_jobs')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scraper_job_subscribers');
    }
};
