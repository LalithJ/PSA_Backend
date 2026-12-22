<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dead-letter for payment events we could not fulfil (F6 + JVZoo IPN).
 * Generic on purpose: provider/event_kind/metadata let plans, subscriptions
 * and other providers be added without another migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_unfulfilled_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);          // stripe | jvzoo
            $table->string('event_id', 255);         // evt_... | JVZoo transaction key
            $table->string('event_type', 64)->nullable();
            $table->string('event_kind', 32);        // topup | subscription | jvzoo_ipn
            $table->string('reference', 255)->nullable(); // session id / receipt
            $table->json('metadata')->nullable();    // identifiers only
            $table->string('reason', 64);            // missing_package | missing_user | unknown_product | ...
            $table->string('status', 16)->default('pending'); // pending | replayed | ignored
            $table->timestamp('replayed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_unfulfilled_events');
    }
};
