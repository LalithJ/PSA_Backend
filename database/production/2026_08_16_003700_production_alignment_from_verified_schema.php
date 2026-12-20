<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * PRODUCTION ALIGNMENT — bring an existing production schema to the final
 * frozen LOCAL schema. Generated from a DIRECT production ↔ local schema
 * comparison (actual DB schemas; migration history was NOT used as truth).
 *
 * FROZEN FINAL VOCABULARY is used everywhere. This migration is a ONE-TIME
 * delta intended to be reviewed and executed manually against production.
 *
 * SCOPE (approved production differences only):
 *   1. Create missing tables : generated_messages, subscriptions, subscription_items
 *   2. users                : RENAME monthly_credits->reveal_monthly_credits,
 *                             topup_credits->reveal_topup_credits (data preserved);
 *                             ADD ai_gen_monthly_credits, ai_gen_topup_credits,
 *                             ai_gen_last_reset_at, stripe_id, pm_type, pm_last_four,
 *                             trial_ends_at; ADD users_stripe_id_index.
 *   3. subscription_plans   : RENAME monthly_credits->reveal_monthly_credits,
 *                             search_limit->monthly_search_limit (data preserved);
 *                             ADD code, daily_search_limit, max_results_per_query,
 *                             ai_gen_limit, annual_price, currency,
 *                             stripe_monthly_price_id, stripe_annual_price_id,
 *                             payment_gateway_required.
 *   4. topup_packages       : ADD wallet, payment_gateway_required.
 *   5. credit_transactions.type : convert enum -> final 8 *_credit values
 *                             (superset -> UPDATE rows -> finalize). History is not
 *                             preserved, but every existing row is kept: only `type`
 *                             changes; amount/user_id/reference_id/timestamps intact.
 *   6. leads.created_at     : relax NOT NULL DEFAULT current_timestamp -> nullable (verified
 *                             production difference).
 *      leads.status is a NO-OP: production already uses VARCHAR(50) NULL DEFAULT 'pending' with
 *      an open application-defined vocabulary (e.g. 'enriched','promoted','failed'). No enum is
 *      imposed and no status value is normalized, so none is removed here.
 *
 * EXCLUDED (people schema is FROZEN): people, people.id, education, experience,
 * social_profiles, my_contacts, revealed_contacts and ALL existing FKs referencing
 * people.id are NOT touched. generated_messages IS created (missing on prod) and its
 * FK to people.id is added without modifying people.id.
 *
 * NOTES:
 * - DB name == API name: backend serializes raw columns, so these names ARE the API.
 * - Signedness: reveal columns stay SIGNED int; AI columns are int unsigned. No
 *   unsigned normalization (rename only, per approved baseline).
 * - RENAME COLUMN is used (not drop+add) so existing production data is preserved.
 */
return new class extends Migration
{
    private const CTX_FINAL = [
        'reveal_monthly_credit', 'reveal_topup_credit', 'reveal_credit_deduction', 'reveal_credit_refund',
        'ai_gen_monthly_credit', 'ai_gen_topup_credit', 'ai_gen_credit_deduction', 'ai_gen_credit_refund',
    ];

    private function enumSql(array $values): string
    {
        return 'ENUM(' . implode(', ', array_map(fn ($v) => "'" . $v . "'", $values)) . ') NOT NULL';
    }

    public function up(): void
    {
        // ------------------------------------------------------------------
        // 1. CREATE missing tables
        // ------------------------------------------------------------------
        if (!Schema::hasTable('generated_messages')) {
            Schema::create('generated_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('contact_id', 255);      // -> people.id (varchar(255)), NOT modified by us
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
                $table->timestamps();

                $table->index(['user_id', 'contact_id', 'created_at'], 'generated_messages_user_id_contact_id_created_at_index');
            });
            // Indexes + FKs (added after column definitions)
            Schema::table('generated_messages', function (Blueprint $table) {
                $table->index('contact_id', 'generated_messages_contact_id_foreign');
                $table->index('credit_transaction_id', 'generated_messages_credit_transaction_id_foreign');
                $table->foreign('contact_id')->references('id')->on('people')->onDelete('cascade');
                $table->foreign('credit_transaction_id')->references('id')->on('credit_transactions')->onDelete('set null');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('subscriptions')) {
            Schema::create('subscriptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('type');
                $table->string('stripe_id');
                $table->string('stripe_status');
                $table->string('stripe_price')->nullable();
                $table->integer('quantity')->nullable();
                $table->timestamp('trial_ends_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->timestamps();

                $table->unique('stripe_id');
                $table->index(['user_id', 'stripe_status'], 'subscriptions_user_id_stripe_status_index');
            });
        }

        if (!Schema::hasTable('subscription_items')) {
            Schema::create('subscription_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('subscription_id');
                $table->string('stripe_id');
                $table->string('stripe_product');
                $table->string('stripe_price');
                $table->string('meter_id')->nullable();
                $table->integer('quantity')->nullable();
                $table->string('meter_event_name')->nullable();
                $table->timestamps();

                $table->unique('stripe_id');
                $table->index(['subscription_id', 'stripe_price'], 'subscription_items_subscription_id_stripe_price_index');
            });
        }

        // ------------------------------------------------------------------
        // 2. users — rename reveal cols (data preserved) + add AI/Stripe cols
        // ------------------------------------------------------------------
        if (Schema::hasColumn('users', 'monthly_credits')) {
            DB::statement('ALTER TABLE users CHANGE COLUMN monthly_credits reveal_monthly_credits INT NOT NULL DEFAULT 0');
        }
        if (Schema::hasColumn('users', 'topup_credits')) {
            DB::statement('ALTER TABLE users CHANGE COLUMN topup_credits reveal_topup_credits INT NOT NULL DEFAULT 0');
        }
        if (!Schema::hasColumn('users', 'ai_gen_monthly_credits')) {
            DB::statement('ALTER TABLE users ADD COLUMN ai_gen_monthly_credits INT UNSIGNED NOT NULL DEFAULT 0');
        }
        if (!Schema::hasColumn('users', 'ai_gen_topup_credits')) {
            DB::statement('ALTER TABLE users ADD COLUMN ai_gen_topup_credits INT UNSIGNED NOT NULL DEFAULT 0');
        }
        if (!Schema::hasColumn('users', 'ai_gen_last_reset_at')) {
            DB::statement('ALTER TABLE users ADD COLUMN ai_gen_last_reset_at TIMESTAMP NULL DEFAULT NULL');
        }
        if (!Schema::hasColumn('users', 'stripe_id')) {
            DB::statement('ALTER TABLE users ADD COLUMN stripe_id VARCHAR(255) NULL DEFAULT NULL');
        }
        if (!Schema::hasColumn('users', 'pm_type')) {
            DB::statement('ALTER TABLE users ADD COLUMN pm_type VARCHAR(255) NULL DEFAULT NULL');
        }
        if (!Schema::hasColumn('users', 'pm_last_four')) {
            DB::statement('ALTER TABLE users ADD COLUMN pm_last_four VARCHAR(4) NULL DEFAULT NULL');
        }
        if (!Schema::hasColumn('users', 'trial_ends_at')) {
            DB::statement('ALTER TABLE users ADD COLUMN trial_ends_at TIMESTAMP NULL DEFAULT NULL');
        }

        // users_stripe_id_index (non-unique) — only if missing
        $hasIdx = DB::select("SELECT COUNT(*) c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'users_stripe_id_index'");
        if ((int) $hasIdx[0]->c === 0) {
            DB::statement('ALTER TABLE users ADD INDEX users_stripe_id_index (stripe_id)');
        }

        // ------------------------------------------------------------------
        // 3. subscription_plans — rename existing (data preserved) + add missing
        // ------------------------------------------------------------------
        if (Schema::hasColumn('subscription_plans', 'monthly_credits')) {
            DB::statement('ALTER TABLE subscription_plans CHANGE COLUMN monthly_credits reveal_monthly_credits INT NOT NULL');
        }
        if (Schema::hasColumn('subscription_plans', 'search_limit')) {
            DB::statement('ALTER TABLE subscription_plans CHANGE COLUMN search_limit monthly_search_limit INT NOT NULL');
        }
        if (!Schema::hasColumn('subscription_plans', 'code')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN code VARCHAR(255) NULL DEFAULT NULL');
        }
        if (!Schema::hasColumn('subscription_plans', 'daily_search_limit')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN daily_search_limit INT UNSIGNED NOT NULL DEFAULT 0');
        }
        if (!Schema::hasColumn('subscription_plans', 'max_results_per_query')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN max_results_per_query INT UNSIGNED NOT NULL DEFAULT 30');
        }
        if (!Schema::hasColumn('subscription_plans', 'ai_gen_limit')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN ai_gen_limit INT UNSIGNED NOT NULL DEFAULT 0');
        }
        if (!Schema::hasColumn('subscription_plans', 'annual_price')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN annual_price DECIMAL(8,2) NOT NULL DEFAULT 0.00');
        }
        if (!Schema::hasColumn('subscription_plans', 'currency')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN currency VARCHAR(3) NOT NULL DEFAULT \'USD\'');
        }
        if (!Schema::hasColumn('subscription_plans', 'stripe_monthly_price_id')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN stripe_monthly_price_id VARCHAR(255) NULL DEFAULT NULL');
        }
        if (!Schema::hasColumn('subscription_plans', 'stripe_annual_price_id')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN stripe_annual_price_id VARCHAR(255) NULL DEFAULT NULL');
        }
        if (!Schema::hasColumn('subscription_plans', 'payment_gateway_required')) {
            DB::statement('ALTER TABLE subscription_plans ADD COLUMN payment_gateway_required TINYINT(1) NOT NULL DEFAULT 0');
        }

        // ------------------------------------------------------------------
        // 4. topup_packages — add missing columns
        // ------------------------------------------------------------------
        if (!Schema::hasColumn('topup_packages', 'wallet')) {
            DB::statement("ALTER TABLE topup_packages ADD COLUMN wallet VARCHAR(255) NOT NULL DEFAULT 'reveal'");
        }
        if (!Schema::hasColumn('topup_packages', 'payment_gateway_required')) {
            DB::statement('ALTER TABLE topup_packages ADD COLUMN payment_gateway_required TINYINT(1) NOT NULL DEFAULT 0');
        }

        // ------------------------------------------------------------------
        // 5. credit_transactions.type -> final 8-value enum (data preserved)
        //    Existing prod enum: ('monthly','topup','reveal_deduction','refund')
        //    Superset contains old + final; UPDATE rows old->final; then finalize.
        // ------------------------------------------------------------------
        $superset = array_merge(
            ['monthly', 'topup', 'reveal_deduction', 'refund'],
            self::CTX_FINAL
        );
        DB::statement('ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql($superset));

        $renameType = [
            'monthly'          => 'reveal_monthly_credit',
            'topup'            => 'reveal_topup_credit',
            'reveal_deduction' => 'reveal_credit_deduction',
            'refund'           => 'reveal_credit_refund',
        ];
        foreach ($renameType as $old => $new) {
            DB::table('credit_transactions')->where('type', $old)->update(['type' => $new]);
        }

        DB::statement('ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql(self::CTX_FINAL));

        // ------------------------------------------------------------------
        // 6. leads.created_at — relax to nullable (VERIFIED production difference).
        //    leads.status is NOT modified: production already uses
        //    VARCHAR(50) NULL DEFAULT 'pending' with an open application-defined
        //    vocabulary (e.g. 'enriched', 'promoted', 'failed'). No enum is
        //    imposed and no status value is normalized/replaced.
        // ------------------------------------------------------------------
        if (Schema::hasColumn('leads', 'created_at')) {
            // Relax NOT NULL DEFAULT current_timestamp -> nullable (safe relaxation)
            DB::statement('ALTER TABLE leads MODIFY COLUMN created_at TIMESTAMP NULL DEFAULT NULL');
        }
    }

    public function down(): void
    {
        // This alignment is a one-time, forward-only DDL intended for manual
        // execution on production. A safe reverse of every operation (esp. enum
        // conversion and rename COLUMN on a live data set) is not guaranteed.
        // Intentionally left as a no-op to avoid data-destructive rollback.
    }
};
