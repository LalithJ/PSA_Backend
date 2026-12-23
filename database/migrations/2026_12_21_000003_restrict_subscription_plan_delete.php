<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * N2: users.subscription_plan_id was ON DELETE CASCADE, so deleting a
 * subscription_plans row silently deleted every user on that plan (and, via
 * their own cascades, their search_history, credit_transactions, contacts,
 * generated_messages, export_requests and search_jobs).
 *
 * The FK is now ON DELETE RESTRICT: a plan that still has users cannot be
 * deleted. Reassign users (or delete them deliberately) first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return; // SQLite cannot ALTER a foreign key in place (test schemas have no FK)
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['subscription_plan_id']);
            $table->foreign('subscription_plan_id')
                ->references('id')
                ->on('subscription_plans')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['subscription_plan_id']);
            $table->foreign('subscription_plan_id')
                ->references('id')
                ->on('subscription_plans')
                ->cascadeOnDelete();
        });
    }
};
