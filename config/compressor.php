<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API Key
    |--------------------------------------------------------------------------
    |
    | The API key of your Compressor account. Create one on the API Keys page
    | of the dashboard at https://app.compressor.app.
    |
    */

    'key' => env('COMPRESSOR_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Requests
    |--------------------------------------------------------------------------
    |
    | The timeout is in seconds and applies to a single HTTP request. Leave it
    | empty for the defaults: 630 seconds for uploads and fetches, which the
    | API can hold open for 10 minutes, and 30 seconds for everything else.
    |
    | A request that fails on a network error, a timeout or one of the status
    | codes 408, 409, 429, 500, 502 and 503 is retried this many times.
    |
    */

    'base_url' => env('COMPRESSOR_BASE_URL', 'https://api.compressor.app'),

    'timeout' => env('COMPRESSOR_TIMEOUT'),

    'max_retries' => env('COMPRESSOR_MAX_RETRIES', 2),

    /*
    |--------------------------------------------------------------------------
    | Default Disk
    |--------------------------------------------------------------------------
    |
    | The filesystem disk Compressor::disk() uses when it is called without a
    | name. Leave it empty to use the default disk of the application.
    |
    */

    'disk' => env('COMPRESSOR_DISK'),

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Where Compressor::disk()->queue() puts its jobs. Leave both empty to use
    | the default connection and queue of the application.
    |
    */

    'queue' => [
        'connection' => env('COMPRESSOR_QUEUE_CONNECTION'),
        'name' => env('COMPRESSOR_QUEUE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | History And Originals
    |--------------------------------------------------------------------------
    |
    | Every file compressed on a disk is recorded in the table
    | "compressor_files", which "php artisan migrate" creates: the sizes
    | before and after, and failures. Compressor::history()->totals() and
    | Compressor::disk()->history($path) read it.
    |
    | With "originals.keep" on, a file is copied to the disk and path below
    | before compression replaces it, and Compressor::disk()->restore($path)
    | puts it back. Originals take space: turn this off, or delete them with
    | "php artisan compressor:prune --originals", when you do not need them.
    |
    | Without the table nothing is recorded and no originals are kept.
    |
    */

    'history' => [
        'enabled' => env('COMPRESSOR_HISTORY', true),
        'connection' => env('COMPRESSOR_HISTORY_CONNECTION'),
    ],

    'originals' => [
        'keep' => env('COMPRESSOR_KEEP_ORIGINALS', true),
        'disk' => env('COMPRESSOR_ORIGINALS_DISK', 'local'),
        'path' => 'compressor/originals',
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | The package registers a route that receives webhook deliveries, checks
    | their signature and turns them into events. The signing secret is on
    | the API Keys page of the dashboard.
    |
    | Set "path" to null to register no route. "url" overrides the address
    | given to the API, for example when the application sits behind a tunnel
    | during development.
    |
    */

    'webhook' => [
        'secret' => env('COMPRESSOR_WEBHOOK_SECRET'),
        'path' => env('COMPRESSOR_WEBHOOK_PATH', 'compressor/webhook'),
        'url' => env('COMPRESSOR_WEBHOOK_URL'),
        'domain' => env('COMPRESSOR_WEBHOOK_DOMAIN'),
        'middleware' => [],

        // How many seconds the timestamp of a delivery may be away from now.
        'tolerance' => 300,

        // Ignore a delivery that was already received. Uses the cache.
        'deduplicate' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Media Library
    |--------------------------------------------------------------------------
    |
    | With spatie/laravel-medialibrary installed, the files of a media item
    | can be compressed as they are added: the original, and each conversion
    | once it has been generated. This happens on the queue set above, and a
    | file keeps its name and its place.
    |
    | "collections" limits it to the collections named, "except_collections"
    | leaves some out. "options" holds the settings of the API for all files,
    | as in the API documentation; converting to another format is left to
    | the conversions of the media library.
    |
    | An original is compressed after its conversions, so that they are made
    | from the file as it was uploaded. "wait_for_conversions" is how many
    | seconds it waits for them at most.
    |
    */

    'media_library' => [
        'enabled' => env('COMPRESSOR_MEDIA_LIBRARY', false),
        'originals' => true,
        'conversions' => true,
        'collections' => [],
        'except_collections' => [],
        'options' => [],
        'wait_for_conversions' => 120,
    ],

];
