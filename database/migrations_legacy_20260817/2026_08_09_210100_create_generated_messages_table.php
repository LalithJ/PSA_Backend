<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * AI-generated targeted B2B messages. One row per successful AI generation/refinement.
     *
     * Notes on adaptations to the existing schema:
     *  - contact_id references people.id which is a UUID (char 36), so we use a
     *    string/uuid column + manual FK (matches experience/education/revealed_contacts).
     *  - The existing app stores a contact's email address(es) as a single
     *    people.email value (either one plain string or a JSON array string).
     *    There is no dedicated email entity, so instead of an email_id FK we store
     *    the selected target email string in `email`.
     *  - skills on people are a JSON array of strings (not separate rows), so the
     *    personalization context snapshot (selected_context JSON) records the
     *    selected skill strings and experience/education ids.
     */
    public function up(): void
    {
        Schema::create('generated_messages', function (Blueprint $table) {
            $table->id();

            // User who generated the message (users.id = bigint)
            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            // Contact/person targeted (people.id = uuid char 36)
            $table->uuid('contact_id');
            $table->foreign('contact_id')
                ->references('id')
                ->on('people')
                ->onDelete('cascade');

            // Selected target email address (string value from people.email array)
            $table->string('email')->nullable();

            // Original user instruction/objective
            $table->text('instruction');

            $table->string('tone')->nullable();
            $table->string('length')->nullable();

            // 'recommended' | 'manual'
            $table->string('personalization_mode');

            // JSON snapshot of the actual contact context used at generation time
            $table->json('selected_context');

            $table->text('subject')->nullable();
            $table->longText('body');

            // AI provider + model used
            $table->string('provider')->nullable();
            $table->string('model')->nullable();

            // Link to the credit expenditure that paid for this generation
            $table->foreignId('credit_transaction_id')
                ->nullable()
                ->constrained('credit_transactions')
                ->nullOnDelete();

            $table->timestamps();

            // History query: WHERE user_id = ? AND contact_id = ? ORDER BY created_at DESC
            $table->index(['user_id', 'contact_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generated_messages');
    }
};
