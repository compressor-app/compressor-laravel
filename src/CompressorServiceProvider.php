<?php

declare(strict_types=1);

namespace Compressor\Laravel;

use Compressor\Client;
use Compressor\Laravel\Console\CheckCommand;
use Compressor\Laravel\Console\PruneCommand;
use Compressor\Laravel\Events\FileRestored;
use Compressor\Laravel\Http\Controllers\WebhookController;
use Compressor\Laravel\Http\Middleware\VerifyWebhookSignature;
use Compressor\Laravel\MediaLibrary\Console\CompressMediaCommand;
use Compressor\Laravel\MediaLibrary\Listeners\CompressAddedMedia;
use Compressor\Laravel\MediaLibrary\Listeners\SyncRestoredMedia;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class CompressorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/compressor.php', 'compressor');

        $this->app->singleton(Compressor::class, fn ($app) => new Compressor($app));
        $this->app->alias(Compressor::class, 'compressor');
        $this->app->singleton(History::class);

        // The client of the PHP SDK can be type-hinted as well.
        $this->app->bind(Client::class, fn ($app) => $app->make(Compressor::class)->client());
    }

    public function boot(): void
    {
        $this->registerWebhookRoute();
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->registerMediaLibrary();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/compressor.php' => config_path('compressor.php'),
            ], 'compressor-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'compressor-migrations');

            $this->commands([
                CheckCommand::class,
                PruneCommand::class,
                ...($this->hasMediaLibrary() ? [CompressMediaCommand::class] : []),
            ]);

            AboutCommand::add('Compressor', fn () => [
                'API key' => config('compressor.key') ? 'set' : '<fg=yellow;options=bold>NOT SET</>',
                'Webhook path' => config('compressor.webhook.path') ?: '<fg=yellow;options=bold>DISABLED</>',
                'Webhook secret' => config('compressor.webhook.secret') ? 'set' : '<fg=yellow;options=bold>NOT SET</>',
                ...($this->hasMediaLibrary() ? ['Media library' => config('compressor.media_library.enabled') ? 'compressed' : 'off'] : []),
                'SDK version' => Client::VERSION,
            ]);
        }
    }

    /**
     * With spatie/laravel-medialibrary installed, its files can be compressed
     * as they are added. The listener looks at the setting each time.
     */
    protected function registerMediaLibrary(): void
    {
        if ($this->hasMediaLibrary()) {
            Event::subscribe(CompressAddedMedia::class);
            Event::listen(FileRestored::class, SyncRestoredMedia::class);
        }
    }

    protected function hasMediaLibrary(): bool
    {
        return class_exists(Media::class);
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
