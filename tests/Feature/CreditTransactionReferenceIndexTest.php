<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2026_12_21_000008 adds a prefix index on credit_transactions.reference_id
 * (191 chars = 764 bytes, safe under MySQL 5.6's 767-byte key limit).
 */
class CreditTransactionReferenceIndexTest extends TestCase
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

        Schema::dropIfExists('credit_transactions');

        Schema::create('credit_transactions', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->integer('amount');
            $t->string('type');
            $t->string('description')->nullable();
            $t->string('reference_id')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'type'], 'credit_transactions_user_id_type_index');
        });
    }

    public function test_migration_adds_and_removes_the_reference_id_index(): void
    {
        $migration = require database_path('migrations/2026_12_21_000008_add_reference_id_index_to_credit_transactions.php');

        $names = fn () => collect(Schema::getIndexes('credit_transactions'))->pluck('name')->all();

        $this->assertNotContains('credit_transactions_reference_id_index', $names());

        $migration->up();
        $this->assertContains('credit_transactions_reference_id_index', $names());

        $migration->down();
        $this->assertNotContains('credit_transactions_reference_id_index', $names());
    }
}
