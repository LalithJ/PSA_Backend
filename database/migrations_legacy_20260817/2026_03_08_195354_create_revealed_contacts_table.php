<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revealed_contacts', function (Blueprint $table) {
            $table->id();
            // The user who performed the reveal
            $table->foreignId('user_id')->constrained()->onDelete('cascade');

            // The ID of the person being revealed (from your people/candidates table)
            $table->string('person_id');

            // The type of data revealed: 'email' or 'phone'
            $table->enum('type', ['email', 'phone']);

            $table->timestamps();

            // Critical: Prevent duplicate entries for the same user, person, and type
            $table->unique(['user_id', 'person_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revealed_contacts');
    }
};
