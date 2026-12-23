<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * One-time migration: the four retired top-up packages are deleted (only when
 * inactive); the seven final packages remain; re-running is a no-op.
 */
class TopupPackageRetiredCleanupTest extends TestCase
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

        Schema::dropIfExists('topup_packages');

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

    private function migration(): object
    {
        return require database_path('migrations/2026_12_23_000002_delete_retired_topup_packages.php');
    }

    private function insertPackage(string $wallet, int $credits, float $price, bool $active, bool $gateway = true): void
    {
        DB::table('topup_packages')->insert([
            'name' => ($wallet === 'ai_gen' ? 'AI Gen' : 'Reveal') . " Credits — {$credits}",
            'credits' => $credits,
            'wallet' => $wallet,
            'price' => $price,
            'payment_gateway_required' => $gateway,
            'stripe_price_id' => null,
            'is_active' => $active,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The state after the final seeder ran over the old catalog: the four
     * old-only rows (inactive) + the seven final packages (reveal:50 and
     * ai_gen:200 were reused in place, so 11 rows total).
     */
    private function seedOldAndFinal(): void
    {
        foreach ([
            ['reveal', 10, 5.00], ['reveal', 200, 70.00],
            ['ai_gen', 50, 10.00], ['ai_gen', 500, 80.00],
        ] as [$wallet, $credits, $price]) {
            $this->insertPackage($wallet, $credits, $price, false);
        }

        foreach ([
            ['reveal', 50, 5.00], ['reveal', 100, 9.00], ['reveal', 300, 25.00], ['reveal', 1000, 75.00],
            ['ai_gen', 200, 5.00], ['ai_gen', 600, 7.00], ['ai_gen', 2000, 16.00],
        ] as [$wallet, $credits, $price]) {
            $this->insertPackage($wallet, $credits, $price, false);
        }
    }

    public function test_retired_rows_are_deleted_and_the_final_seven_remain(): void
    {
        $this->seedOldAndFinal();
        $this->assertSame(11, DB::table('topup_packages')->count());

        $this->migration()->up();

        $rows = DB::table('topup_packages')->get();
        $keys = $rows->map(fn ($r) => $r->wallet . ':' . $r->credits)->sort()->values()->all();

        $this->assertSame([
            'ai_gen:200', 'ai_gen:2000', 'ai_gen:600',
            'reveal:100', 'reveal:1000', 'reveal:300', 'reveal:50',
        ], $keys, 'the four retired rows must be gone, the seven final ones must remain');

        $this->assertSame(7, $rows->count());
    }

    public function test_rerunning_the_migration_is_a_noop(): void
    {
        $this->seedOldAndFinal();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(7, DB::table('topup_packages')->count());
    }

    public function test_an_active_retired_row_is_not_deleted(): void
    {
        $this->insertPackage('reveal', 10, 5.00, true);
        $this->insertPackage('reveal', 50, 5.00, false);
        $this->insertPackage('ai_gen', 200, 5.00, false);

        $this->migration()->up();

        $this->assertSame(3, DB::table('topup_packages')->count(), 'active rows are left for manual review');
        $this->assertTrue(DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 10)->exists());
        $this->assertTrue(DB::table('topup_packages')->where('wallet', 'reveal')->where('credits', 50)->exists());
        $this->assertTrue(DB::table('topup_packages')->where('wallet', 'ai_gen')->where('credits', 200)->exists());
    }
}
