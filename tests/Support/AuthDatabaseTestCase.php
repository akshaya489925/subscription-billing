<?php

namespace Tests\Support;

use Tests\TestCase;

abstract class AuthDatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'auth_test',
            'database.connections.auth_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
            'cache.default' => 'array',
            'cache.limiter' => 'array',
            'session.driver' => 'array',
        ]);

        $this->artisan('migrate', ['--database' => 'auth_test'])->assertSuccessful();
    }
}
