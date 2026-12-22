<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Align subscription_plans.price with the confirmed live catalog:
 *   starter 15.00 / pro 39.00 / enterprise 79.00
 *
 * Price only — annual_price is deliberately left untouched (the campaign has no
 * annual pricing; 2026_12_21_000004 zeroes it). Idempotent; safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        $prices = [
            'starter' => 15.00,
            'pro' => 39.00,
            'enterprise' => 79.00,
        ];

        foreach ($prices as $slug => $price) {
            DB::table('subscription_plans')
                ->where('slug', $slug)
                ->update(['price' => $price, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $prices = [
            'starter' => 19.00,
            'pro' => 49.00,
            'enterprise' => 99.00,
        ];

        foreach ($prices as $slug => $price) {
            DB::table('subscription_plans')
                ->where('slug', $slug)
                ->update(['price' => $price, 'updated_at' => now()]);
        }
    }
};
