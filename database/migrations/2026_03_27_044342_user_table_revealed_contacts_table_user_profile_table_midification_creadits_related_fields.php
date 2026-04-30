<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 1. Cleanup Users Table
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('credits'); // Drop the dangerous old field

            // Move subscription logic here for "Single Source of Truth"
            $table->string('subscription_plan')->default('free')->after('topup_credits');
            $table->timestamp('subscription_expires_at')->nullable()->after('subscription_plan');
        });

        // 2. Fix Revealed Contacts Consistency & Auditing
        Schema::table('revealed_contacts', function (Blueprint $table) {
            // Fix the type mismatch (was VARCHAR 255, now CHAR 36 to match people.id)
            $table->char('person_id', 36)->change();

            // Add Foreign Key to People
            $table->foreign('person_id')->references('id')->on('people')->onDelete('cascade');

            // Add the Audit Link to Transactions
            $table->unsignedBigInteger('credit_transaction_id')->nullable()->after('type');
            $table->foreign('credit_transaction_id')->references('id')->on('credit_transactions')->onDelete('set null');

            $table->index('credit_transaction_id');
        });

        // 3. Cleanup User Profiles (Remove the moved fields)
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropColumn(['subscription_plan', 'subscription_expires_at']);
        });
    }

    public function down(): void
    {
        // Reverse logic if needed...
    }
};
