<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('experience', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('person_id');
            $table->string('company');
            $table->string('position');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->text('description')->nullable();
            $table->boolean('current')->default(false);
            $table->timestamps();

            // Foreign key
            $table->foreign('person_id')
                ->references('id')
                ->on('people')
                ->onDelete('cascade');

            // Indexes
            $table->index('person_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('experience');
    }
};
