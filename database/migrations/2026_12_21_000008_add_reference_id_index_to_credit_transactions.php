<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * credit_transactions.reference_id is looked up on every Stripe top-up webhook
 * (session-id idempotency check) and by replay. Prefix index 191 × 4 = 764
 * bytes — safe under MySQL 5.6's 767-byte key limit and fully usable on 8.x
 * for cs_… session ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_transactions', function (Blueprint $table) {
            $table->rawIndex('reference_id(191)', 'credit_transactions_reference_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('credit_transactions', function (Blueprint $table) {
            $table->dropIndex('credit_transactions_reference_id_index');
        });
    }
};
