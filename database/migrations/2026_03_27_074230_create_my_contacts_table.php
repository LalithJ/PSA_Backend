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
        Schema::create('my_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->uuid('person_id');

            // Tracks if it started as a 'manual' save or a 'reveal'
            $table->enum('source', ['manual', 'reveal'])->default('manual');

            // The state toggle: can be false initially, then updated to true
            $table->boolean('is_revealed')->default(false);
            $table->timestamp('revealed_at')->nullable();

            $table->timestamps();

            // CRITICAL: This prevents duplicates and allows for "Update or Create" logic
            $table->unique(['user_id', 'person_id']);

            // Foreign key link to your main B2B people table
            $table->foreign('person_id')->references('id')->on('people')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('my_contacts');
    }
};
