<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add a `wallet` discriminator to topup_packages so the same package table
     * can sell credits for either of the two independent credit wallets:
     *   'reveal' -> adds to users.topup_credits      (CreditTransaction type: topup)
     *   'ai_gen' -> adds to users.ai_gen_topup        (CreditTransaction type: ai_topup)
     *
     * Also seeds initial packages for both wallets. Prices/Stripe IDs are
     * placeholders; Stripe checkout integration is wired later (the schema keeps
     * stripe_price_id for when real Stripe Products/Price API objects are linked).
     */
    public function up(): void
    {
        Schema::table('topup_packages', function (Blueprint $table) {
            // 'reveal' | 'ai_gen' — which credit wallet this package tops up.
            $table->string('wallet')->default('reveal')->after('credits');
        });

        $now = now();

        // Reveal credit packages.
        DB::table('topup_packages')->insert([
            ['name' => 'Reveal Credits — 10', 'credits' => 10, 'wallet' => 'reveal', 'price' => 5.00, 'stripe_price_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Reveal Credits — 50', 'credits' => 50, 'wallet' => 'reveal', 'price' => 20.00, 'stripe_price_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Reveal Credits — 200', 'credits' => 200, 'wallet' => 'reveal', 'price' => 70.00, 'stripe_price_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // AI generation credit packages.
        DB::table('topup_packages')->insert([
            ['name' => 'AI Gen Credits — 50', 'credits' => 50, 'wallet' => 'ai_gen', 'price' => 10.00, 'stripe_price_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'AI Gen Credits — 200', 'credits' => 200, 'wallet' => 'ai_gen', 'price' => 35.00, 'stripe_price_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'AI Gen Credits — 500', 'credits' => 500, 'wallet' => 'ai_gen', 'price' => 80.00, 'stripe_price_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('topup_packages', function (Blueprint $table) {
            $table->dropColumn('wallet');
        });
    }
};
