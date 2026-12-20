<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seed the baseline top-up packages.
 *
 * Two wallets: reveal and ai_gen, each with 3 credit tiers. `payment_gateway_required`
 * is false (direct-add / immediate credit) until real Stripe billing is wired; the
 * `stripe_price_id` is null until a live Stripe price exists.
 *
 * Matches the current baseline catalog exactly:
 *   Reveal: 10 / 50 / 200 credits  ($5 / $20 / $70)
 *   AI Gen: 50 / 200 / 500 credits ($10 / $35 / $80)
 */
class TopupPackageSeeder extends Seeder
{
    public function run(): void
    {
        $packages = [
            ['name' => 'Reveal Credits — 10',  'credits' => 10,  'wallet' => 'reveal', 'price' => 5.00,  'is_active' => true],
            ['name' => 'Reveal Credits — 50',  'credits' => 50,  'wallet' => 'reveal', 'price' => 20.00, 'is_active' => true],
            ['name' => 'Reveal Credits — 200', 'credits' => 200, 'wallet' => 'reveal', 'price' => 70.00, 'is_active' => true],
            ['name' => 'AI Gen Credits — 50',  'credits' => 50,  'wallet' => 'ai_gen', 'price' => 10.00, 'is_active' => true],
            ['name' => 'AI Gen Credits — 200', 'credits' => 200, 'wallet' => 'ai_gen', 'price' => 35.00, 'is_active' => true],
            ['name' => 'AI Gen Credits — 500', 'credits' => 500, 'wallet' => 'ai_gen', 'price' => 80.00, 'is_active' => true],
        ];

        foreach ($packages as $pkg) {
            DB::table('topup_packages')->updateOrInsert(
                ['wallet' => $pkg['wallet'], 'credits' => $pkg['credits']],
                array_merge($pkg, [
                    'payment_gateway_required' => false,
                    'stripe_price_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
            );
        }
    }
}
