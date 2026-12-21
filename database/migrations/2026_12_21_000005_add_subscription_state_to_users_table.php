<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription state for the JVZoo onboarding flow:
 *  - suspended_at              : set by RFND / CGBK / INSF; blocks access with NO grace.
 *                                A later SALE (reversed refund) clears it.
 *  - subscription_source       : 'jvzoo' (later 'stripe', ...)
 *  - subscription_product_id   : external product id (cproditem) — grace days are looked up from it
 *  - subscription_price_paid   : stored as received (amount unit ambiguous in JVZIPN v1)
 *  - subscription_currency     : ISO code, default USD
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('subscription_expires_at');
            $table->string('subscription_source', 32)->nullable()->after('suspended_at');
            $table->string('subscription_product_id', 64)->nullable()->after('subscription_source');
            $table->decimal('subscription_price_paid', 10, 2)->nullable()->after('subscription_product_id');
            $table->string('subscription_currency', 3)->nullable()->default('USD')->after('subscription_price_paid');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'suspended_at',
                'subscription_source',
                'subscription_product_id',
                'subscription_price_paid',
                'subscription_currency',
            ]);
        });
    }
};
