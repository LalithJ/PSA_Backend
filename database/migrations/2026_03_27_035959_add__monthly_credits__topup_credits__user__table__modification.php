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
            // Current 'credits' field usually represents monthly. 
            // Let's be explicit to avoid confusion.
            $table->integer('monthly_credits')->default(0)->after('email');

            // This pool NEVER resets at the end of the month.
            $table->integer('topup_credits')->default(0)->after('monthly_credits');

            // Tracking the last reset date prevents double-resetting or missing a reset
            $table->timestamp('last_credit_reset_at')->nullable();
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
