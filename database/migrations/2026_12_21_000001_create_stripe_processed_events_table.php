<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_processed_events', function (Blueprint $table) {
            // Stripe event id (evt_...). PRIMARY KEY makes the claim atomic:
            // a duplicate delivery cannot insert a second row.
            $table->string('event_id')->primary();
            $table->string('type')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_processed_events');
    }
};
