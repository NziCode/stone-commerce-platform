<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\ConfigurationUrlParser;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits()
    {
        // Laravel can reset the database inside the parent hook, before setUp() returns.
        $traits = class_uses_recursive(static::class);
        if (array_intersect([RefreshDatabase::class, DatabaseMigrations::class, DatabaseTruncation::class], $traits)) {
            $name = config('database.default');
            $connection = (new ConfigurationUrlParser)->parseConfiguration(
                config("database.connections.{$name}", [])
            );

            if (($connection['driver'] ?? null) !== 'sqlite' || ($connection['database'] ?? null) !== ':memory:') {
                $this->markTestSkipped('Database reset tests require DB_CONNECTION=sqlite and DB_DATABASE=:memory:.');
            }
        }

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // A developer's .env may hold real SMS gateway credentials — a test must never reach them.
        config([
            'services.kavenegar.api_key'               => null,
            'services.kavenegar.sender'                => null,
            'services.kavenegar.review_notify_numbers' => null,
        ]);
    }
}
