<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every accepted JVZIPN v1 notification is persisted here BEFORE processing
 * (200 is only returned after this insert). The unique event_key gives
 * idempotency: one receipt can produce several notifications (SALE, BILL,
 * RFND, CANCEL-REBILL, ...) and rebills reuse the receipt, so the key is a
 * hash of ctransreceipt + ctransaction + ctranstime.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jvzoo_ipn_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 64)->unique();
            $table->string('receipt', 128)->nullable();
            $table->string('transaction_type', 32)->nullable();
            $table->string('product_id', 64)->nullable();
            $table->string('status', 16)->default('received'); // received | processed | failed | unknown_product
            $table->text('error')->nullable();
            $table->json('payload'); // raw IPN fields (identifiers only — no secrets)
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['receipt']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jvzoo_ipn_events');
    }
};
