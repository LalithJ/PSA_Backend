<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * N2: users.subscription_plan_id must be ON DELETE RESTRICT after
 * 2026_12_21_000003_restrict_subscription_plan_delete. Deleting a plan that
 * still has users must fail; before the migration it cascaded and deleted the
 * users (and all their data) silently.
 */
class SubscriptionPlanDeleteGuardTest extends TestCase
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

        Schema::disableForeignKeyConstraints();
        Schema::dropIfExists('users');
        Schema::dropIfExists('subscription_plans');
        Schema::enableForeignKeyConstraints();

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->timestamps();
        });

        // Mirrors the ORIGINAL schema: CASCADE.
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->unsignedBigInteger('subscription_plan_id');
            $t->timestamps();
            $t->foreign('subscription_plan_id')
                ->references('id')
                ->on('subscription_plans')
                ->cascadeOnDelete();
        });
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_21_000003_restrict_subscription_plan_delete.php');
    }

    private function seedPlanWithUser(): array
    {
        $planId = DB::table('subscription_plans')->insertGetId([
            'slug' => 'starter',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $userId = DB::table('users')->insertGetId([
            'name' => 'Plan User',
            'email' => 'plan-user@example.com',
            'password' => 'x',
            'subscription_plan_id' => $planId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$planId, $userId];
    }

    public function test_original_schema_cascades_plan_delete_to_users(): void
    {
        [$planId, $userId] = $this->seedPlanWithUser();

        // Documents the pre-fix behaviour this migration removes.
        DB::table('subscription_plans')->where('id', $planId)->delete();

        $this->assertDatabaseMissing('users', ['id' => $userId]);
    }

    public function test_deleting_a_plan_with_users_is_blocked_after_the_migration(): void
    {
        [$planId, $userId] = $this->seedPlanWithUser();

        $this->migration()->up();

        try {
            DB::table('subscription_plans')->where('id', $planId)->delete();
            $this->fail('Deleting a plan that still has users must be blocked by the FK.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('foreign key', strtolower($e->getMessage()));
        }

        $this->assertDatabaseHas('users', ['id' => $userId]);
        $this->assertDatabaseHas('subscription_plans', ['id' => $planId]);
    }

    public function test_deleting_a_plan_without_users_still_works(): void
    {
        $planId = DB::table('subscription_plans')->insertGetId([
            'slug' => 'unused',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->up();

        DB::table('subscription_plans')->where('id', $planId)->delete();

        $this->assertDatabaseMissing('subscription_plans', ['id' => $planId]);
    }

    public function test_down_restores_cascade_behaviour(): void
    {
        [$planId, $userId] = $this->seedPlanWithUser();

        $migration = $this->migration();
        $migration->up();
        $migration->down();

        DB::table('subscription_plans')->where('id', $planId)->delete();

        $this->assertDatabaseMissing('users', ['id' => $userId]);
    }
}
