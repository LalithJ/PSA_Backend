<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    /**
     * Each test class builds its own schema in setUp() and drops only the
     * tables it owns. Tables left behind by a previous test/class can
     * reference `users` via FK (MySQL refuses the next drop) or collide by
     * name, so every test starts from an empty test database.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
    }
}
