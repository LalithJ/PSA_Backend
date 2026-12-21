<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Dedicated test database used by phpunit.xml (DB_DATABASE).
     */
    private const TEST_DATABASE = 'people_search_gui_test';

    /**
     * Each test class builds its own schema in setUp() and drops only the
     * tables it owns. Tables left behind by a previous test/class can
     * reference `users` via FK (MySQL refuses the next drop) or collide by
     * name, so every test starts from an empty test database.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSafeTestDatabase();

        Schema::dropAllTables();
    }

    /**
     * Hard guard for the destructive per-test wipe: it may only run when the
     * application is in the `testing` environment AND the connection points at
     * a *_test database (expected: people_search_gui_test). Anything else
     * (staging, production, a mistyped .env, a cached config) throws before a
     * single table is touched.
     */
    private function assertSafeTestDatabase(): void
    {
        if (!app()->environment('testing')) {
            throw new RuntimeException(sprintf(
                'Refusing to drop tables: APP_ENV is "%s", expected "testing".',
                app()->environment(),
            ));
        }

        $database = (string) DB::connection()->getDatabaseName();

        if ($database === '' || !str_ends_with($database, '_test')) {
            throw new RuntimeException(sprintf(
                'Refusing to drop tables: database "%s" does not end with "_test" (expected "%s").',
                $database,
                self::TEST_DATABASE,
            ));
        }
    }
}
