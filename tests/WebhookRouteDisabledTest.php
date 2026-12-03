<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests;

use Compressor\Laravel\Facades\Compressor;
use Illuminate\Support\Facades\Route;

class WebhookRouteDisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('compressor.webhook.path', null);
    }

    public function test_no_route_is_registered_without_a_path(): void
    {
        $this->assertFalse(Route::has('compressor.webhook'));

        $this->expectException(\LogicException::class);

        Compressor::webhookUrl();
    }
}
