<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('person_id');
            $table->string('platform');
            $table->string('url');
            $table->string('username')->nullable();
            $table->timestamps();

            // Foreign key
            $table->foreign('person_id')
                ->references('id')
                ->on('people')
                ->onDelete('cascade');

            // Indexes
            $table->index('person_id');
            $table->index('platform');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_profiles');
    }
};
