<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests;

use Compressor\Client;
use Compressor\Exception\CompressorException;
use Compressor\Laravel\Compressor as Manager;
use Compressor\Laravel\Facades\Compressor;
use Illuminate\Support\Facades\Route;

class ServiceProviderTest extends TestCase
{
    public function test_it_binds_the_manager_the_facade_and_the_sdk_client(): void
    {
        $manager = $this->app->make(Manager::class);

        $this->assertSame($manager, $this->app->make('compressor'));
        $this->assertSame($manager, Compressor::getFacadeRoot());
        $this->assertInstanceOf(Client::class, $this->app->make(Client::class));
        $this->assertSame($manager->client(), $this->app->make(Client::class));
    }

    public function test_it_merges_the_default_config(): void
    {
        $this->assertSame('https://api.compressor.app', config('compressor.base_url'));
        $this->assertSame('compressor/webhook', config('compressor.webhook.path'));
        $this->assertSame(300, config('compressor.webhook.tolerance'));
    }

    public function test_a_missing_api_key_is_explained_when_the_api_is_first_used(): void
    {
        config(['compressor.key' => null]);

        // Resolving the manager is fine: an application without a key still boots.
        $manager = $this->app->make(Manager::class);

        $this->expectException(CompressorException::class);
        $this->expectExceptionMessage('COMPRESSOR_API_KEY');

        $manager->client();
    }

    public function test_it_registers_the_webhook_route_outside_the_web_group(): void
    {
        $route = Route::getRoutes()->getByName('compressor.webhook');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('compressor/webhook', $route->uri());
        $this->assertNotContains('web', $route->gatherMiddleware());
        $this->assertSame('http://localhost/compressor/webhook', Compressor::webhookUrl());
    }

    public function test_a_configured_webhook_url_wins(): void
    {
        config(['compressor.webhook.url' => 'https://tunnel.example.com/hook']);

        $this->assertSame('https://tunnel.example.com/hook', Compressor::webhookUrl());
    }

    public function test_the_check_command_reports_the_account(): void
    {
        Compressor::fake();

        $this->artisan('compressor:check')
            ->expectsOutputToContain('The API key works.')
            ->expectsOutputToContain('Fake key')
            ->assertSuccessful();
    }

    public function test_the_check_command_fails_without_a_key(): void
    {
        config(['compressor.key' => null]);

        $this->artisan('compressor:check')
            ->expectsOutputToContain('COMPRESSOR_API_KEY')
            ->assertFailed();
    }

    public function test_it_shows_up_in_the_about_command(): void
    {
        $this->artisan('about')->expectsOutputToContain('Compressor')->assertSuccessful();
    }
}
