<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TopUpService;
use Database\Seeders\TopupPackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Final top-up catalog (item n): seeder idempotency, activation by Stripe
 * price id, old-row deactivation, and the purchase guards on a seeded DB.
 */
class TopupPackageSeederTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // no-op: schema created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['credit_transactions', 'topup_packages', 'users'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamps();
        });

        Schema::create('credit_transactions', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->integer('amount');
            $t->string('type');
            $t->string('description')->nullable();
            $t->string('reference_id')->nullable();
            $t->timestamps();
        });

        Schema::create('topup_packages', function ($t) {
            $t->id();
            $t->string('name');
            $t->integer('credits');
            $t->string('wallet')->default('reveal');
            $t->boolean('payment_gateway_required')->default(false);
            $t->decimal('price', 8, 2);
            $t->string('stripe_price_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
    }

    private function runSeeder(): void
    {
        $this->artisan('db:seed', ['--class' => TopupPackageSeeder::class, '--force' => true])->assertExitCode(0);
    }

    private function setPrices(array $prices): void
    {
        config(['topup.prices' => $prices]);
    }

    private function oldCatalog(): void
    {
        foreach ([
            ['reveal', 10, 5.00], ['reveal', 50, 20.00], ['reveal', 200, 70.00],
            ['ai_gen', 50, 10.00], ['ai_gen', 200, 35.00], ['ai_gen', 500, 80.00],
        ] as [$wallet, $credits, $price]) {
            DB::table('topup_packages')->insert([
                'name' => ($wallet === 'ai_gen' ? 'AI Gen' : 'Reveal') . " Credits — {$credits}",
                'credits' => $credits, 'wallet' => $wallet, 'price' => $price,
                'payment_gateway_required' => false, 'stripe_price_id' => null, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_fresh_seed_creates_the_seven_final_packages_all_inactive_without_price_ids(): void
    {
        $this->setPrices([]);
        $this->runSeeder();

        $rows = DB::table('topup_packages')->orderBy('id')->get();
        $this->assertCount(7, $rows);

        $expected = [
            ['reveal', 50, '5.00'], ['reveal', 100, '9.00'], ['reveal', 300, '25.00'], ['reveal', 1000, '75.00'],
            ['ai_gen', 200, '5.00'], ['ai_gen', 600, '7.00'], ['ai_gen', 2000, '16.00'],
        ];

        foreach ($expected as $i => [$wallet, $credits, $price]) {
            $row = $rows[$i];
            $this->assertSame($wallet, $row->wallet);
            $this->assertSame($credits, (int) $row->credits);
            $this->assertSame($price, $row->price);
            $this->assertSame(1, (int) $row->payment_gateway_required, 'every package requires the gateway');
            $this->assertNull($row->stripe_price_id);
            $this->assertSame(0, (int) $row->is_active, 'no price id -> inactive');
            $this->assertSame(
                ($wallet === 'ai_gen' ? 'AI Gen' : 'Reveal') . " Credits — {$credits}",
                $row->name
            );
        }
    }

    public function test_packages_become_active_when_their_price_ids_are_configured(): void
    {
        $this->setPrices([
            'reveal:50' => 'price_r50',
            'ai_gen:200' => 'price_a200',
        ]);
        $this->runSeeder();

        $active = DB::table('topup_packages')->where('is_active', true)->orderBy('id')->get();
        $this->assertCount(2, $active);
        $this->assertSame('reveal', $active[0]->wallet);
        $this->assertSame('price_r50', $active[0]->stripe_price_id);
        $this->assertSame('ai_gen', $active[1]->wallet);
        $this->assertSame('price_a200', $active[1]->stripe_price_id);

        $this->assertSame(5, DB::table('topup_packages')->where('is_active', false)->count());
    }

    public function test_rerunning_keeps_existing_price_ids_and_never_blanks_them(): void
    {
        $this->setPrices(['reveal:50' => 'price_r50']);
        $this->runSeeder();

        // Re-run with the env ids gone: the stored id must survive.
        $this->setPrices([]);
        $this->runSeeder();

        $row = DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 50)->first();
        $this->assertSame('price_r50', $row->stripe_price_id);
        $this->assertSame(1, (int) $row->is_active);
        $this->assertSame(7, DB::table('topup_packages')->count(), 're-run must not create duplicates');

        // Re-run with a new id: it replaces the old one.
        $this->setPrices(['reveal:50' => 'price_r50_v2']);
        $this->runSeeder();
        $row = DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 50)->first();
        $this->assertSame('price_r50_v2', $row->stripe_price_id);
    }

    public function test_old_catalog_rows_are_deactivated_and_reused_rows_updated_in_place(): void
    {
        $this->oldCatalog();
        $this->assertSame(6, DB::table('topup_packages')->count());

        $this->setPrices([]);
        $this->runSeeder();

        $rows = DB::table('topup_packages')->get();
        $this->assertSame(11, $rows->count(), '7 final + 4 old-only rows; nothing deleted');

        $byKey = [];
        foreach ($rows as $r) {
            $byKey[$r->wallet . ':' . $r->credits] = $r;
        }

        // Reused keys: updated in place (same row id, new price, gateway required).
        $this->assertSame('5.00', $byKey['reveal:50']->price);
        $this->assertSame(1, (int) $byKey['reveal:50']->payment_gateway_required);
        $this->assertSame('5.00', $byKey['ai_gen:200']->price);

        // Old-only rows: inactive, still present.
        foreach (['reveal:10', 'reveal:200', 'ai_gen:50', 'ai_gen:500'] as $key) {
            $this->assertSame(0, (int) $byKey[$key]->is_active, "{$key} must be deactivated");
        }
    }

    public function test_seeding_over_the_old_catalog_keeps_one_reveal50_and_one_ai_gen200_at_the_new_prices(): void
    {
        $this->oldCatalog();
        $this->setPrices([]);
        $this->runSeeder();

        // Reused keys: exactly one row each, at the new price.
        $this->assertSame(1, DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 50)->count());
        $this->assertSame(1, DB::table('topup_packages')->where('wallet', 'ai_gen')->where('credits', 200)->count());

        $reveal50 = DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 50)->first();
        $this->assertSame('5.00', $reveal50->price);
        $this->assertSame('Reveal Credits — 50', $reveal50->name);
        $this->assertSame(1, (int) $reveal50->payment_gateway_required);
        $this->assertSame(0, (int) $reveal50->is_active, 'no price id -> inactive');

        $ai200 = DB::table('topup_packages')->where('wallet', 'ai_gen')->where('credits', 200)->first();
        $this->assertSame('5.00', $ai200->price);
        $this->assertSame('AI Gen Credits — 200', $ai200->name);
        $this->assertSame(1, (int) $ai200->payment_gateway_required);
        $this->assertSame(0, (int) $ai200->is_active, 'no price id -> inactive');

        // No duplicate (wallet, credits) anywhere.
        $dupes = DB::table('topup_packages')
            ->select('wallet', 'credits', DB::raw('COUNT(*) as n'))
            ->groupBy('wallet', 'credits')
            ->having('n', '>', 1)
            ->get();
        $this->assertCount(0, $dupes, 'duplicate (wallet, credits) rows: ' . $dupes->toJson());

        // The other old rows are inactive (and kept).
        foreach (['reveal:10', 'reveal:200', 'ai_gen:50', 'ai_gen:500'] as $key) {
            [$wallet, $credits] = explode(':', $key);
            $row = DB::table('topup_packages')->where('wallet', $wallet)->where('credits', (int) $credits)->first();
            $this->assertNotNull($row, "{$key} must be kept");
            $this->assertSame(0, (int) $row->is_active, "{$key} must be inactive");
        }

        $this->assertSame(11, DB::table('topup_packages')->count(), '7 final + 4 old-only rows');
    }

    public function test_direct_purchase_by_a_normal_user_is_refused_on_the_seeded_db(): void
    {
        $this->setPrices([]);
        $this->runSeeder();

        $user = User::create([
            'name' => 'T', 'email' => 'user@example.com', 'password' => bcrypt('x'),
        ]);
        $package = DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 50)->first();

        // Simulate a legacy non-gateway package that is (wrongly) active.
        DB::table('topup_packages')->where('id', $package->id)->update([
            'is_active' => true,
            'payment_gateway_required' => false,
        ]);

        try {
            app(TopUpService::class)->purchase($user->id, (int) $package->id);
            $this->fail('direct purchase must be refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('Direct top-up purchases are disabled.', $e->getMessage());
        }

        $this->assertSame(0, (int) $user->fresh()->reveal_topup_credits);
        $this->assertSame(0, DB::table('credit_transactions')->count());
    }

    public function test_a_package_with_a_blank_price_id_reports_payment_not_configured_and_adds_no_credits(): void
    {
        $this->setPrices([]);
        $this->runSeeder();

        $user = User::create([
            'name' => 'T', 'email' => 'user@example.com', 'password' => bcrypt('x'),
        ]);
        $package = DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 100)->first();

        // Misconfigured row: active but no Stripe price id.
        DB::table('topup_packages')->where('id', $package->id)->update(['is_active' => true]);

        $result = app(TopUpService::class)->purchase($user->id, (int) $package->id);

        $this->assertFalse($result['applied']);
        $this->assertTrue($result['payment_required']);
        $this->assertFalse($result['payment_configured']);
        $this->assertNull($result['stripe_checkout_url']);
        $this->assertSame('Payment is not configured for this package.', $result['message']);
        $this->assertSame(0, (int) $user->fresh()->reveal_topup_credits);
        $this->assertSame(0, DB::table('credit_transactions')->count());
    }
}
