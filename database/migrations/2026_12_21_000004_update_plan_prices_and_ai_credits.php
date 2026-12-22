<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * JVZoo campaign catalog (owner decision, 2026-12-21):
 *   Starter  $15/mo 300 reveal, 300 AI, 1,000 searches/mo, 30/query  (trial $3/7d is a JVZoo product setting)
 *   Pro      $39/mo 1,000 reveal, 1,000 AI, 10,000 searches/mo, 50/query
 *   Enterprise $79/mo (limits unchanged)
 * No annual pricing in this campaign -> annual_price zeroed.
 *
 * Idempotent: updates by slug; safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        $plans = [
            'starter' => ['ai_gen_limit' => 300, 'price' => 15.00, 'annual_price' => 0.00],
            'pro' => ['ai_gen_limit' => 1000, 'price' => 39.00, 'annual_price' => 0.00],
            'enterprise' => ['price' => 79.00, 'annual_price' => 0.00],
        ];

        foreach ($plans as $slug => $values) {
            DB::table('subscription_plans')
                ->where('slug', $slug)
                ->update($values + ['updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $plans = [
            'starter' => ['ai_gen_limit' => 100, 'price' => 19.00, 'annual_price' => 190.00],
            'pro' => ['ai_gen_limit' => 300, 'price' => 49.00, 'annual_price' => 490.00],
            'enterprise' => ['price' => 99.00, 'annual_price' => 990.00],
        ];

        foreach ($plans as $slug => $values) {
            DB::table('subscription_plans')
                ->where('slug', $slug)
                ->update($values + ['updated_at' => now()]);
        }
    }
};
