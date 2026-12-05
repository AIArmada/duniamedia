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

        $connection = $app['db']->connection();

        if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'duniamedia_test') {
            throw new RuntimeException('The test database connection is not the expected isolated database.');
        }

        return $app;
    }
}
