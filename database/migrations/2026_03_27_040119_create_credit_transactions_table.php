<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->integer('amount'); // e.g., -1 for a reveal, +50 for a purchase
            $table->enum('type', ['monthly', 'topup']); // Which pool was hit?
            $table->string('description'); // e.g., "Reveal: John Doe", "Purchased Starter Pack"
            $table->string('reference_id')->nullable(); // Link to Stripe Charge ID or Person ID
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
    }
};
