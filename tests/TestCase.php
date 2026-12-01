<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Test memakai satu koneksi yang dibungkus transaksi, jadi koneksi per peran dimatikan di sini.
        config(['database.role_connections' => []]);
    }
}
