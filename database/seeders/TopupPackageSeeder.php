<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seed the FINAL top-up catalog (item n).
 *
 *   Reveal:  50 / 100 / 300 / 1000 credits  ($5 / $9 / $25 / $75)
 *   AI Gen:  200 / 600 / 2000 credits       ($5 / $7 / $16)
 *
 * All packages are payment_gateway_required = true. The Stripe one-time price
 * id comes from config('topup.prices') (env STRIPE_TOPUP_PRICE_<WALLET>_<N>);
 * a package is active only when its price id is non-empty.
 *
 * Idempotent and safe to re-run on a live DB:
 *  - keyed on (wallet, credits): reveal 50 and ai_gen 200 already exist and
 *    are updated in place (no duplicates);
 *  - an existing non-empty stripe_price_id is never overwritten with blank;
 *  - rows that are not in the catalog (the old six) are deactivated, never
 *    deleted (credit history references them).
 */
class TopupPackageSeeder extends Seeder
{
    /** @var array<int, array{wallet: string, credits: int, price: float}> */
    public const CATALOG = [
        ['wallet' => 'reveal', 'credits' => 50,   'price' => 5.00],
        ['wallet' => 'reveal', 'credits' => 100,  'price' => 9.00],
        ['wallet' => 'reveal', 'credits' => 300,  'price' => 25.00],
        ['wallet' => 'reveal', 'credits' => 1000, 'price' => 75.00],
        ['wallet' => 'ai_gen', 'credits' => 200,  'price' => 5.00],
        ['wallet' => 'ai_gen', 'credits' => 600,  'price' => 7.00],
        ['wallet' => 'ai_gen', 'credits' => 2000, 'price' => 16.00],
    ];

    public static function nameFor(string $wallet, int $credits): string
    {
        $label = $wallet === 'ai_gen' ? 'AI Gen' : 'Reveal';

        return "{$label} Credits \u{2014} {$credits}";
    }

    public function run(): void
    {
        $prices = (array) config('topup.prices', []);
        $catalogKeys = [];

        foreach (self::CATALOG as $pkg) {
            $key = $pkg['wallet'] . ':' . $pkg['credits'];
            $catalogKeys[] = $key;

            $configured = trim((string) ($prices[$key] ?? ''));

            $existing = DB::table('topup_packages')
                ->where('wallet', $pkg['wallet'])
                ->where('credits', $pkg['credits'])
                ->first();

            // Never replace a configured price id with a blank one.
            $priceId = $configured !== '' ? $configured : ($existing?->stripe_price_id ?? null);
            $priceId = is_string($priceId) && trim($priceId) !== '' ? trim($priceId) : null;

            $row = [
                'name' => self::nameFor($pkg['wallet'], $pkg['credits']),
                'price' => $pkg['price'],
                'payment_gateway_required' => true,
                'stripe_price_id' => $priceId,
                'is_active' => $priceId !== null,
                'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('topup_packages')->where('id', $existing->id)->update($row);
            } else {
                DB::table('topup_packages')->insert($row + [
                    'wallet' => $pkg['wallet'],
                    'credits' => $pkg['credits'],
                    'created_at' => now(),
                ]);
            }
        }

        // Everything not in the final catalog (the old six) is deactivated,
        // never deleted: credit_transactions.reference_id still points at them.
        $rows = DB::table('topup_packages')->get(['id', 'wallet', 'credits', 'is_active']);
        foreach ($rows as $row) {
            $key = $row->wallet . ':' . $row->credits;
            if (! in_array($key, $catalogKeys, true) && $row->is_active) {
                DB::table('topup_packages')->where('id', $row->id)->update([
                    'is_active' => false,
                    'updated_at' => now(),
                ]);
            }
        }
    }
}
