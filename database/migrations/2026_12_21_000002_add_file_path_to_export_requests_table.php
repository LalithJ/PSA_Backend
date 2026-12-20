<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('export_requests', function (Blueprint $table) {
            // Storage path of the generated file on the private `local` disk.
            $table->string('file_path')->nullable()->after('download_url');
        });
    }

    public function down(): void
    {
        Schema::table('export_requests', function (Blueprint $table) {
            $table->dropColumn('file_path');
        });
    }
};
