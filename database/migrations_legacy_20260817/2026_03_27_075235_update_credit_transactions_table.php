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
        Schema::table('credit_transactions', function (Blueprint $table) {
            // 1. Update the Enum to include deductions (Using raw SQL for Enum compatibility)
            DB::statement("ALTER TABLE credit_transactions MODIFY COLUMN type ENUM('monthly', 'topup', 'reveal_deduction', 'refund') NOT NULL");

            // 2. Make description nullable
            $table->string('description')->nullable()->change();

            // 3. Add index for performance
            $table->index(['user_id', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
