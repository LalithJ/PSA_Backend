<?php

namespace Tests\Feature;

use App\Models\EmailScraperJob;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmailScraperJobLeadsTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // no-op: schema created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['leads', 'email_scraper_jobs'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('email_scraper_jobs', function ($t) {
            $t->id();
            $t->char('job_uuid', 36)->unique();
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('pending');
            $t->integer('progress')->default(0);
            $t->text('error_message')->nullable();
            $t->json('search_params')->nullable();
            $t->string('search_type')->default('contact_enrichment');
            $t->string('match_type')->default('email');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('leads', function ($t) {
            $t->string('linkedin_url')->primary();
            $t->string('linkedin_slug')->nullable();
            $t->char('job_uuid', 36)->nullable();
            $t->unsignedBigInteger('scraper_job_id')->nullable();
            $t->string('status', 50)->nullable()->default('pending');
            $t->timestamps();
        });
    }

    public function test_leads_relation_joins_on_job_uuid_not_scraper_job_id(): void
    {
        $job = EmailScraperJob::create([
            'job_uuid' => 'email-job-1',
            'user_id' => 1,
            'status' => 'completed',
            'match_type' => 'email',
        ]);

        Lead::create([
            'linkedin_url' => 'https://linkedin.com/in/mine',
            'linkedin_slug' => 'mine',
            'job_uuid' => 'email-job-1',
        ]);

        // Unrelated lead: different job_uuid, but numeric scraper_job_id that
        // happens to equal the email job's id. Must NOT be returned.
        $unrelated = Lead::create([
            'linkedin_url' => 'https://linkedin.com/in/unrelated',
            'linkedin_slug' => 'unrelated',
            'job_uuid' => 'scraper-job-99',
        ]);
        $unrelated->forceFill(['scraper_job_id' => $job->id])->save();

        $leads = $job->leads()->get();

        $this->assertCount(1, $leads);
        $this->assertSame('https://linkedin.com/in/mine', $leads->first()->linkedin_url);
    }
}
