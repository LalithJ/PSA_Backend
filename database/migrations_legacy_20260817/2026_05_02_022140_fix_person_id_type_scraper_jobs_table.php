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
       // Create a migration to fix person_id type
Schema::table('scraper_jobs', function (Blueprint $table) {
    // Drop existing foreign key if any
    $table->dropColumn('person_id');
});

Schema::table('scraper_jobs', function (Blueprint $table) {
    $table->char('person_id', 36)->nullable()->after('lead_id');
    $table->foreign('person_id')->references('id')->on('people')->onDelete('set null');
    $table->index('person_id');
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
