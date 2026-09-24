<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {

        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->integer('amount');
            $table->enum('type', ['reveal_monthly_credit', 'reveal_topup_credit', 'reveal_credit_deduction', 'reveal_credit_refund', 'ai_gen_monthly_credit', 'ai_gen_topup_credit', 'ai_gen_credit_deduction', 'ai_gen_credit_refund']);
            $table->string('description')->nullable();
            $table->string('reference_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(["user_id","type"], 'credit_transactions_user_id_type_index');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('my_contacts', function (Blueprint $table) {
            $table->char('id', 36);
            $table->unsignedBigInteger('user_id');
            $table->string('person_id');
            $table->enum('source', ['manual', 'reveal'])->default('manual');
            $table->boolean('is_revealed')->default(false);
            $table->timestamp('revealed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->unique(["user_id","person_id"], 'my_contacts_user_id_person_id_unique');
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('revealed_contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('person_id');
            $table->enum('type', ['email', 'phone']);
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(["credit_transaction_id"], 'revealed_contacts_credit_transaction_id_index');
            $table->unique(["user_id","person_id","type"], 'revealed_contacts_user_id_person_id_type_unique');
            $table->foreign('credit_transaction_id')->references('id')->on('credit_transactions')->nullOnDelete();
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('generated_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('contact_id');
            $table->string('email')->nullable();
            $table->text('instruction');
            $table->string('tone')->nullable();
            $table->string('length')->nullable();
            $table->string('personalization_mode');
            $table->json('selected_context');
            $table->text('subject')->nullable();
            $table->longText('body');
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(["user_id","contact_id","created_at"], 'generated_messages_user_id_contact_id_created_at_index');
            $table->foreign('contact_id')->references('id')->on('people')->cascadeOnDelete();
            $table->foreign('credit_transaction_id')->references('id')->on('credit_transactions')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('generated_messages');
        Schema::dropIfExists('revealed_contacts');
        Schema::dropIfExists('my_contacts');
        Schema::dropIfExists('credit_transactions');
    }
};
