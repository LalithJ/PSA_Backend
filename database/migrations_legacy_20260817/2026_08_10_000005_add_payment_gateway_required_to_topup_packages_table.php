<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add a flag controlling whether a top-up package requires a real payment
     * gateway before credits are applied.
     *
     *   false (default) -> TopUpService credits the wallet immediately (direct-add).
     *   true            -> TopUpService returns a "payment required" response and
     *                      does NOT credit until a real gateway/webhook confirms
     *                      payment (Stripe-ready). Prevents accidental free credits
     *                      on launch if a package is meant to be paid.
     */
    public function up(): void
    {
        Schema::table('topup_packages', function (Blueprint $table) {
            $table->boolean('payment_gateway_required')->default(false)->after('wallet');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('topup_packages', function (Blueprint $table) {
            $table->dropColumn('payment_gateway_required');
        });
    }
};
