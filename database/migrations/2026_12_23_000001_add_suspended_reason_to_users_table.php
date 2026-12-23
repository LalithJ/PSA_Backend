<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why the account is suspended: RFND / CGBK / INSF (the JVZoo event type).
 *
 * A later BILL only lifts an INSF suspension (the recovered rebill); a refund
 * or chargeback suspension stays until a new SALE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('suspended_reason', 16)->nullable()->after('suspended_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('suspended_reason');
        });
    }
};
