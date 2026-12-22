<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * JVZoo campaign catalog: 2026_12_21_000004_update_plan_prices_and_ai_credits
 * (Starter $15 / 300 AI, Pro $39 / 1,000 AI, Enterprise $79, annual_price zeroed).
 */
class SubscriptionPlanCatalogTest extends TestCase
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

        Schema::dropIfExists('subscription_plans');

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('name');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('monthly_search_limit')->default(0);
            $t->integer('daily_search_limit')->default(0);
            $t->integer('max_results_per_query')->default(30);
            $t->integer('ai_gen_limit')->default(0);
            $t->decimal('price', 8, 2)->default(0);
            $t->decimal('annual_price', 8, 2)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        foreach ([
            ['slug' => 'starter', 'name' => 'Starter', 'reveal_monthly_credits' => 300, 'monthly_search_limit' => 1000, 'daily_search_limit' => 200, 'max_results_per_query' => 30, 'ai_gen_limit' => 100, 'price' => 19.00, 'annual_price' => 190.00],
            ['slug' => 'pro', 'name' => 'Pro', 'reveal_monthly_credits' => 1000, 'monthly_search_limit' => 10000, 'daily_search_limit' => 800, 'max_results_per_query' => 50, 'ai_gen_limit' => 300, 'price' => 49.00, 'annual_price' => 490.00],
            ['slug' => 'enterprise', 'name' => 'Enterprise', 'reveal_monthly_credits' => 5000, 'monthly_search_limit' => 50000, 'daily_search_limit' => 2400, 'max_results_per_query' => 70, 'ai_gen_limit' => 1000, 'price' => 99.00, 'annual_price' => 990.00],
        ] as $p) {
            DB::table('subscription_plans')->insert($p + ['created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_21_000004_update_plan_prices_and_ai_credits.php');
    }

    public function test_migration_applies_the_campaign_catalog(): void
    {
        $this->migration()->up();

        $starter = DB::table('subscription_plans')->where('slug', 'starter')->first();
        $this->assertSame(300, (int) $starter->ai_gen_limit);
        $this->assertEquals(15.00, (float) $starter->price);
        $this->assertEquals(0.00, (float) $starter->annual_price);
        $this->assertSame(1000, (int) $starter->monthly_search_limit);
        $this->assertSame(30, (int) $starter->max_results_per_query);

        $pro = DB::table('subscription_plans')->where('slug', 'pro')->first();
        $this->assertSame(1000, (int) $pro->ai_gen_limit);
        $this->assertEquals(39.00, (float) $pro->price);
        $this->assertEquals(0.00, (float) $pro->annual_price);

        $enterprise = DB::table('subscription_plans')->where('slug', 'enterprise')->first();
        $this->assertEquals(79.00, (float) $enterprise->price);
        $this->assertEquals(0.00, (float) $enterprise->annual_price);
        $this->assertSame(1000, (int) $enterprise->ai_gen_limit);
    }

    public function test_migration_is_idempotent_and_reversible(): void
    {
        $this->migration()->up();
        $this->migration()->up();

        $this->assertEquals(15.00, (float) DB::table('subscription_plans')->where('slug', 'starter')->value('price'));

        $this->migration()->down();

        $this->assertEquals(19.00, (float) DB::table('subscription_plans')->where('slug', 'starter')->value('price'));
        $this->assertEquals(190.00, (float) DB::table('subscription_plans')->where('slug', 'starter')->value('annual_price'));
        $this->assertSame(100, (int) DB::table('subscription_plans')->where('slug', 'starter')->value('ai_gen_limit'));
    }
}
