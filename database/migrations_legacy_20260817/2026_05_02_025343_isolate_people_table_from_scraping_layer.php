<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // ==========================================
        // 1. CLEAN UP SCRAPER_JOBS TABLE
        // ==========================================
        Schema::table('scraper_jobs', function (Blueprint $table) {
            // Drop foreign key if exists (must happen before dropping column)
            if (Schema::hasColumn('scraper_jobs', 'person_id')) {
                // Check if foreign key exists before trying to drop
                $foreignKeys = DB::select("
                    SELECT CONSTRAINT_NAME 
                    FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE 
                    WHERE TABLE_NAME = 'scraper_jobs' 
                    AND COLUMN_NAME = 'person_id'
                    AND TABLE_SCHEMA = DATABASE()
                ");
                
                if (count($foreignKeys) > 0) {
                    $table->dropForeign(['person_id']);
                }
                
                $table->dropColumn('person_id');
            }
        });

        // ==========================================
        // 2. CLEAN UP LEADS TABLE
        // ==========================================
        Schema::table('leads', function (Blueprint $table) {
            // Remove person_id if exists (leads should only link to job, not person)
            if (Schema::hasColumn('leads', 'person_id')) {
                $table->dropColumn('person_id');
            }
        });

        // ==========================================
        // 3. CLEAN UP PEOPLE TABLE - ENFORCE SHARED POOL INTEGRITY
        // ==========================================
        Schema::table('people', function (Blueprint $table) {
            // Drop old relational columns if they exist (no links back to scraping layer)
            if (Schema::hasColumn('people', 'lead_id')) {
                $table->dropColumn('lead_id');
            }
            
            if (Schema::hasColumn('people', 'scraper_job_id')) {
                $table->dropColumn('scraper_job_id');
            }
            
            if (Schema::hasColumn('people', 'job_uuid')) {
                $table->dropColumn('job_uuid');
            }
        });

        // Make linkedin_url unique (natural key to prevent duplicate people)
        // Need to handle this separately because changing column uniqueness requires care
        if (Schema::hasColumn('people', 'linkedin_url')) {
            // First clean up any duplicate linkedin_urls (keep the oldest record)
            $duplicates = DB::table('people')
                ->select('linkedin_url', DB::raw('COUNT(*) as count'))
                ->whereNotNull('linkedin_url')
                ->groupBy('linkedin_url')
                ->having('count', '>', 1)
                ->get();
            
            foreach ($duplicates as $duplicate) {
                // Keep the oldest record, delete newer duplicates
                $oldestId = DB::table('people')
                    ->where('linkedin_url', $duplicate->linkedin_url)
                    ->orderBy('created_at', 'asc')
                    ->value('id');
                
                DB::table('people')
                    ->where('linkedin_url', $duplicate->linkedin_url)
                    ->where('id', '!=', $oldestId)
                    ->delete();
            }
            
            // Now add unique constraint
            Schema::table('people', function (Blueprint $table) {
                $table->unique('linkedin_url', 'people_linkedin_url_unique');
            });
        }

        // ==========================================
        // 4. ENSURE MY_CONTACTS IS THE ONLY LINK TO PEOPLE
        // ==========================================
        // Verify my_contacts has proper foreign key (should already exist, but ensure)
        Schema::table('my_contacts', function (Blueprint $table) {
            // Check if foreign key exists, if not, add it
            $foreignKeys = DB::select("
                SELECT CONSTRAINT_NAME 
                FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE 
                WHERE TABLE_NAME = 'my_contacts' 
                AND COLUMN_NAME = 'person_id'
                AND TABLE_SCHEMA = DATABASE()
            ");
            
            if (count($foreignKeys) === 0) {
                $table->foreign('person_id')->references('id')->on('people')->onDelete('cascade');
            }
        });
    }

    /**
     * Reverse the migrations (rollback).
     */
    public function down(): void
    {
        // Remove unique constraint from people.linkedin_url
        Schema::table('people', function (Blueprint $table) {
            $table->dropUnique('people_linkedin_url_unique');
        });

        // Add back old columns if needed for rollback
        Schema::table('scraper_jobs', function (Blueprint $table) {
            $table->char('person_id', 36)->nullable()->after('lead_id');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->char('person_id', 36)->nullable()->after('scraper_job_id');
        });
    }
};