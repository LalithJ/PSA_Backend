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
        Schema::table('users', function (Blueprint $table) {
            // Add name fields to users if they don't exist
            if (!Schema::hasColumn('users', 'first_name')) {
                $table->string('first_name')->nullable()->after('id');
                $table->string('last_name')->nullable()->after('first_name');
            }
        });

        // DATA MIGRATION: Move names from profile to user table
        $profiles = DB::table('user_profiles')->get();
        foreach ($profiles as $profile) {
            DB::table('users')->where('id', $profile->user_id)->update([
                'first_name' => $profile->first_name,
                'last_name' => $profile->last_name,
            ]);
        }

        Schema::table('user_profiles', function (Blueprint $table) {
            // Drop the Ghosts
            $table->dropColumn(['email', 'role', 'first_name', 'last_name']);
        });

        Schema::table('users', function (Blueprint $table) {
            // Drop the old combined name field
            $table->dropColumn('name');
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
