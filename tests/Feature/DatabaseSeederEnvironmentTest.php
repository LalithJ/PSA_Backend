<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PeopleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Item w.4: DatabaseSeeder runs PeopleSeeder only in local/testing.
 */
class DatabaseSeederEnvironmentTest extends TestCase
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

        foreach (['topup_packages', 'subscription_plans'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('code')->nullable();
            $t->string('name');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('monthly_search_limit')->default(0);
            $t->integer('daily_search_limit')->default(0);
            $t->integer('ai_gen_limit')->default(0);
            $t->integer('max_results_per_query')->default(30);
            $t->decimal('price', 8, 2)->default(0);
            $t->decimal('annual_price', 8, 2)->default(0);
            $t->string('currency', 8)->default('USD');
            $t->string('stripe_product_id')->nullable();
            $t->string('stripe_monthly_price_id')->nullable();
            $t->string('stripe_annual_price_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('payment_gateway_required')->default(false);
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

    /** Bind a spy PeopleSeeder so we can see whether the seeder was called. */
    private function spyPeopleSeeder(): \stdClass
    {
        $flag = new \stdClass();
        $flag->called = false;

        $this->app->bind(PeopleSeeder::class, function () use ($flag) {
            return new class($flag) extends PeopleSeeder {
                public function __construct(public \stdClass $flag)
                {
                }

                public function run(): void
                {
                    $this->flag->called = true;
                }
            };
        });

        return $flag;
    }

    public function test_people_seeder_is_not_called_in_production(): void
    {
        $this->app['env'] = 'production';
        $flag = $this->spyPeopleSeeder();

        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertExitCode(0);

        $this->assertFalse($flag->called, 'PeopleSeeder must not run in production');
        $this->assertSame(3, \Illuminate\Support\Facades\DB::table('subscription_plans')->count());
        $this->assertSame(7, \Illuminate\Support\Facades\DB::table('topup_packages')->count());
    }

    public function test_people_seeder_runs_in_testing_and_local(): void
    {
        foreach (['testing', 'local'] as $env) {
            $this->app['env'] = $env;
            $flag = $this->spyPeopleSeeder();

            $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertExitCode(0);

            $this->assertTrue($flag->called, "PeopleSeeder must run in {$env}");
        }
    }
}
