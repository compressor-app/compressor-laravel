<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests;

use Compressor\Laravel\CompressorServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const SECRET = 'whsec_test';

    protected function getPackageProviders($app): array
    {
        return [CompressorServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('compressor.key', 'test-key');
        $app['config']->set('compressor.webhook.secret', self::SECRET);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'testing');
    }
}
