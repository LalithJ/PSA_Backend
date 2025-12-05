<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('export_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->onDelete('cascade'); // Change to foreignId
            $table->uuid('search_id')->nullable();
            $table->enum('format', ['csv', 'pdf', 'excel']);
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->string('download_url')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // Foreign key for search_id (UUID to UUID - this is correct)
            $table->foreign('search_id')
                ->references('id')
                ->on('search_history')
                ->onDelete('set null');

            // Indexes
            $table->index('user_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_requests');
    }
};
