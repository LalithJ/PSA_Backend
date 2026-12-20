<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // TARGETING: search_history (singular)
        Schema::table('search_history', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'idx_user_search_usage');
        });
    }

    public function down(): void
    {
        Schema::table('search_history', function (Blueprint $table) {
            $table->dropIndex('idx_user_search_usage');
        });
    }
};
