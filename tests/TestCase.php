<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $app['config']->set([
            'cache.default' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'sync',
        ]);

        $expected = env('EXPECTED_DB_CONNECTION', 'sqlite');
        $connection = $app['db']->connection();

        if ($connection->getDriverName() !== $expected || $connection->getDatabaseName() !== ($expected === 'pgsql' ? 'duniamedia_test' : ':memory:')) {
            throw new RuntimeException('The test database connection is not the expected isolated database.');
        }

        return $app;
    }
}
