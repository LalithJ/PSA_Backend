<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotency key for JVZoo BILL events: the event key of the last BILL that
 * extended this user's subscription. A reclaimed stale event (crash after the
 * user update, before the IPN row was marked processed) is skipped instead of
 * extending the subscription a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('jvzoo_bill_event_key', 64)->nullable()->after('subscription_product_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('jvzoo_bill_event_key');
        });
    }
};
