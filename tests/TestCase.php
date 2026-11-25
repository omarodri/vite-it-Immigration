<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Safety guard: abort BEFORE RefreshDatabase / DatabaseMigrations run if the
     * resolved database is not a dedicated test database. Protects the dev DB
     * (e.g. when bootstrap/cache/config.php makes phpunit.xml env values be ignored).
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if ($connection !== 'mysql' || ! str_ends_with($database, '_testing')) {
            throw new \RuntimeException(
                "Refusing to run tests against [{$connection}:{$database}]. "
                .'Expected a MySQL database ending in "_testing". '
                .'Run `php artisan config:clear` and check phpunit.xml.'
            );
        }

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Make API requests "stateful" like the real SPA (Sanctum starts the
        // session only for SANCTUM_STATEFUL_DOMAINS). EnsureSingleSession (Spec 53)
        // requires a session on every authenticated request.
        $this->withHeader('Referer', 'http://localhost');
    }
}
