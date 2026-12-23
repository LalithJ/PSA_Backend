<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Real-migrations smoke test: runs the actual `database/migrations` against the
 * test database and asserts the schema the runtime depends on exists.
 *
 * This catches the migration-drift class of bug: the other feature tests build
 * their tables by hand, so a migration that is missing/broken (or a column the
 * runtime reads that no migration creates) would otherwise stay invisible.
 */
class MigrationsTest extends TestCase
{
    public function test_real_migrations_create_the_runtime_schema(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);

        foreach ([
            'users', 'subscription_plans', 'people', 'credit_transactions',
            'revealed_contacts', 'my_contacts', 'email_scraper_jobs', 'credit_holds',
            'jvzoo_ipn_events', 'payment_unfulfilled_events', 'stripe_processed_events',
            'export_requests', 'search_jobs', 'search_provider_attempts',
            'generated_messages', 'personal_access_tokens',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table: {$table}");
        }

        // Columns added by the 2026-12-21/22 migrations.
        $this->assertTrue(Schema::hasColumn('users', 'suspended_at'));
        $this->assertTrue(Schema::hasColumn('users', 'subscription_product_id'));
        $this->assertTrue(Schema::hasColumn('users', 'jvzoo_bill_event_key'));
        $this->assertTrue(Schema::hasColumn('credit_holds', 'status'));
        $this->assertTrue(Schema::hasColumn('credit_holds', 'source'));
        $this->assertTrue(Schema::hasColumn('credit_holds', 'expires_at'));
        $this->assertTrue(Schema::hasColumn('jvzoo_ipn_events', 'event_key'));
        $this->assertTrue(Schema::hasColumn('payment_unfulfilled_events', 'reason'));

        // Seeder + campaign catalog (Starter $15, no annual). Migrations alone
        // do not insert plan rows; the seeder is the documented fresh-install step.
        Artisan::call('db:seed', ['--class' => \Database\Seeders\SubscriptionPlanSeeder::class, '--force' => true]);

        $starter = DB::table('subscription_plans')->where('slug', 'starter')->first();
        $this->assertNotNull($starter, 'starter plan missing after migrations');
        $this->assertEquals(15.00, (float) $starter->price);
        $this->assertSame(300, (int) $starter->ai_gen_limit);
        $this->assertEquals(0.00, (float) $starter->annual_price);

        // N2: deleting a plan must not cascade-delete its users (migration 000003).
        $fk = DB::selectOne(
            "select DELETE_RULE as rule from information_schema.REFERENTIAL_CONSTRAINTS
             where CONSTRAINT_SCHEMA = database() and TABLE_NAME = 'users'
             and CONSTRAINT_NAME = 'users_subscription_plan_id_foreign'"
        );
        $this->assertNotNull($fk, 'users.subscription_plan_id FK missing');
        $this->assertSame('RESTRICT', strtoupper((string) $fk->rule));
    }

    public function test_schema_dump_has_the_restrict_fk(): void
    {
        $dump = file_get_contents(database_path('schema/mysql-schema.sql'));

        $this->assertStringContainsString(
            'CONSTRAINT `users_subscription_plan_id_foreign` FOREIGN KEY (`subscription_plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE RESTRICT',
            $dump,
            'schema dump must match migration 2026_12_21_000003 (RESTRICT)'
        );
        $this->assertStringNotContainsString(
            'CONSTRAINT `users_subscription_plan_id_foreign` FOREIGN KEY (`subscription_plan_id`) REFERENCES `subscription_plans` (`id`) ON DELETE CASCADE',
            $dump
        );
    }
}
