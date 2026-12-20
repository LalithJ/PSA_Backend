<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->onDelete('cascade'); // Change to foreignId
            $table->uuid('person_id');
            $table->enum('status', ['pending', 'accepted', 'rejected'])->default('pending');
            $table->timestamps();

            // Foreign key for person_id (this is correct - UUID to UUID)
            $table->foreign('person_id')
                ->references('id')
                ->on('people')
                ->onDelete('cascade');

            // Unique constraint
            $table->unique(['user_id', 'person_id']);

            // Indexes
            $table->index('user_id');
            $table->index('person_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connections');
    }
};
