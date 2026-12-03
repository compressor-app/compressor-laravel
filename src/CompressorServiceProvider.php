<?php

declare(strict_types=1);

namespace Compressor\Laravel;

use Compressor\Client;
use Compressor\Laravel\Console\CheckCommand;
use Compressor\Laravel\Http\Controllers\WebhookController;
use Compressor\Laravel\Http\Middleware\VerifyWebhookSignature;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class CompressorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/compressor.php', 'compressor');

        $this->app->singleton(Compressor::class, fn ($app) => new Compressor($app));
        $this->app->alias(Compressor::class, 'compressor');

        // The client of the PHP SDK can be type-hinted as well.
        $this->app->bind(Client::class, fn ($app) => $app->make(Compressor::class)->client());
    }

    public function boot(): void
    {
        $this->registerWebhookRoute();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/compressor.php' => config_path('compressor.php'),
            ], 'compressor-config');

            $this->commands([CheckCommand::class]);

            AboutCommand::add('Compressor', fn () => [
                'API key' => config('compressor.key') ? 'set' : '<fg=yellow;options=bold>NOT SET</>',
                'Webhook path' => config('compressor.webhook.path') ?: '<fg=yellow;options=bold>DISABLED</>',
                'Webhook secret' => config('compressor.webhook.secret') ? 'set' : '<fg=yellow;options=bold>NOT SET</>',
                'SDK version' => Client::VERSION,
            ]);
        }
    }

    protected function registerWebhookRoute(): void
    {
        $path = config('compressor.webhook.path');

        if (! is_string($path) || trim($path, '/ ') === '') {
            return;
        }

        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        // Outside the "web" group on purpose: no session, no CSRF check.
        $route = Route::post($path, WebhookController::class)
            ->middleware([VerifyWebhookSignature::class, ...(array) config('compressor.webhook.middleware', [])])
            ->name('compressor.webhook');

        if ($domain = config('compressor.webhook.domain')) {
            $route->domain($domain);
        }
    }
}
