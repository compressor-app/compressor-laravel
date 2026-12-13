# Compressor for Laravel

[![Packagist](https://img.shields.io/packagist/v/compressor-app/compressor-laravel.svg)](https://packagist.org/packages/compressor-app/compressor-laravel) [![CI](https://github.com/compressor-app/compressor-laravel/actions/workflows/ci.yml/badge.svg)](https://github.com/compressor-app/compressor-laravel/actions/workflows/ci.yml) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

> **Try Compressor free.** Every account starts with 200 MB of compression and full API access. No credit card needed. [Create a free account](https://app.compressor.app/signup?utm_source=github&utm_medium=readme&utm_campaign=compressor-laravel)

The official Laravel package for the [Compressor API](https://compressor.app/docs/api/getting-started).
Compress, convert and resize images, video, audio, documents and other files: from a request, from a URL, or right where they are stored on a filesystem disk.

[Overview and recipes](https://compressor.app/integrations/laravel) · [Documentation](https://compressor.app/docs/api/integrations/laravel) · [API reference](https://compressor.app/docs/api/getting-started) · [PHP SDK](https://github.com/compressor-app/compressor-php) · [API keys](https://app.compressor.app) · [Help](https://compressor.app/help)

```php
use Compressor\Laravel\Facades\Compressor;

// Compress a file where it is stored, and write the result back
Compressor::disk('s3')->compress('avatars/42.jpg');

// The same in a queued job
Compressor::disk('s3')->queue('videos/intro.mov', [
    'video' => ['output' => ['format' => 'mp4', 'codec' => 'h264']],
]);

// An upload from a request
$job = Compressor::upload($request->file('photo'), [
    'image' => ['resize' => ['mode' => 'cover', 'width' => 640, 'height' => 480]],
]);
```

It is built on the [PHP SDK](https://github.com/compressor-app/compressor-php), so retries, idempotency keys and job polling work the same way, and every setting of the API can be passed as it is written in the API documentation.

## Requirements

- PHP 8.2 or later
- Laravel 12 or 13

## Installation

```sh
composer require compressor-app/compressor-laravel
```

The service provider and the `Compressor` facade are registered automatically. Add your API key, and the webhook signing secret if you use webhooks, to `.env`. The key is on the API Keys page of the [dashboard](https://app.compressor.app), the signing secret on its Webhooks page:

```ini
COMPRESSOR_API_KEY=your-api-key
COMPRESSOR_WEBHOOK_SECRET=your-signing-secret
```

Check the setup:

```sh
php artisan compressor:check
```

To change other settings, publish the configuration file to `config/compressor.php`:

```sh
php artisan vendor:publish --tag=compressor-config
```

## Files on a disk

Most files in a Laravel application live on a filesystem disk. `Compressor::disk()` compresses them in place:

```php
$file = Compressor::disk('s3')->compress('avatars/42.jpg');

$file->path;            // "avatars/42.jpg"
$file->savedBytes();    // 184320
$file->savedPercent();  // 61.4
$file->url();           // Storage::disk('s3')->url('avatars/42.jpg')
$file->job;             // the job, with sizes and formats before and after
```

`disk()` without a name uses the `compressor.disk` setting, or the default disk of the application.

The second argument holds the settings of the API, exactly as in the [API documentation](https://compressor.app/docs/api/processing/images):

```php
Compressor::disk('s3')->compress('avatars/42.jpg', [
    'image' => [
        'compression' => 'ultra',
        'resize' => ['mode' => 'cover', 'width' => 400, 'height' => 400],
    ],
]);
```

### Where the result goes

| Call | Result |
| --- | --- |
| `compress('a.jpg')` | Replaces `a.jpg`. |
| `compress('a.png', ['image' => ['output' => ['format' => 'webp']]])` | Writes `a.webp` next to it. `a.png` is kept. |
| `compress('tmp/a.mov', to: 'videos/1.mp4')` | Writes to the given path. The original is kept. |
| `compress('tmp/a.mov', to: 'videos/1.mp4', toDisk: 's3')` | Writes to another disk. |

Three things to know:

- A result that is not smaller than the file it would replace is not written. `$file->written` is then `false`, and the original stays as it is.
- The result keeps the visibility of the original.
- An original that is kept is yours to delete: `Storage::disk('s3')->delete($file->sourcePath)`.

The file is streamed from the disk to the API and the result is streamed back, so large files do not have to fit in memory.

### In the background

A compression can take a while, so in a request it usually belongs on the queue. `queue()` takes the same arguments as `compress()` and dispatches a job:

```php
Compressor::disk('s3')->queue('videos/intro.mov', [
    'video' => ['compression' => 'high'],
]);
```

Listen for the result:

```php
use Compressor\Laravel\Events\FileCompressed;
use Compressor\Laravel\Events\FileCompressionFailed;
use Illuminate\Support\Facades\Event;

Event::listen(function (FileCompressed $event) {
    Video::where('path', $event->file->sourcePath)->update([
        'path' => $event->file->path,
        'size' => $event->file->job->output['size'],
    ]);
});

Event::listen(function (FileCompressionFailed $event) {
    Log::warning("Could not compress {$event->path}", ['exception' => $event->exception]);
});
```

`FileCompressed` is dispatched after every `compress()`, queued or not. `FileCompressionFailed` is dispatched when a queued job has failed for good.

The job is `Compressor\Laravel\Jobs\CompressFile`, and it can be dispatched and chained like any other job:

```php
use Compressor\Laravel\Jobs\CompressFile;

CompressFile::dispatch('s3', 'videos/intro.mov')->delay(now()->addMinute());
```

It is tried up to 3 times, but only when another attempt can help: a server error, a timeout, a rate limit. A file the API refused, such as an unsupported format, fails at once. Its connection and queue come from `compressor.queue` in the configuration (`COMPRESSOR_QUEUE_CONNECTION`, `COMPRESSOR_QUEUE`).

The job waits while the file is processed, which can take minutes for a long video. Give the queue worker a `--timeout` and the connection a `retry_after` above the job's timeout of 960 seconds, or use [webhooks](#webhooks) for long jobs.

## Uploads and URLs

`upload()` sends a file and returns the finished job. It accepts what Laravel hands you: an uploaded file from a request, a path, a stream resource or an `SplFileInfo`.

```php
$job = Compressor::upload($request->file('photo'), [
    'image' => ['output' => ['format' => 'webp']],
]);

$job->url;           // where the result can be downloaded, for 2 hours
$job->savedPercent;  // 71.3
$job->download(storage_path('app/photo.webp'));
$bytes = $job->contents();
```

`fetch()` has the API download the file from a public URL instead:

```php
$job = Compressor::fetch('https://www.example.com/video.mp4', [
    'video' => ['resize' => ['width' => 1280, 'height' => 720]],
]);
```

Both wait until the job is completed, unless you set `async` or a `webhook`:

```php
$job = Compressor::fetch('https://www.example.com/video.mp4', ['async' => true]);

$job->id;      // "38a8bb5e-…"
$job->status;  // "enqueued"

// Later
$current = Compressor::jobs()->get($job->id);   // any status
$done = Compressor::jobs()->wait($job->id);     // polls until completed
```

To write results straight to your own bucket, use a [storage connector](https://compressor.app/docs/api/storage) with the `store` option. `Compressor::account()` returns the account behind the key and what is left of its quota.

For everything else the PHP SDK offers, `Compressor::client()` returns its client. It can also be injected: type-hint `Compressor\Client`.

## Webhooks

With a webhook the API calls your application when a job is finished, so nothing has to wait. The package registers the route, checks the signature of every delivery and turns it into events.

Pass `'webhook' => true` to use the route of the package:

```php
Compressor::fetch('https://www.example.com/video.mp4', [
    'video' => ['compression' => 'high'],
    'webhook' => true,
]);
```

Then listen:

```php
use Compressor\Laravel\Events\CompressionCompleted;
use Compressor\Laravel\Events\CompressionFailed;

Event::listen(function (CompressionCompleted $event) {
    $event->job->id;
    $event->job->url;
    $event->job->output['size'];
});

Event::listen(function (CompressionFailed $event) {
    $event->job->error['code'];
});
```

| Event | When |
| --- | --- |
| `WebhookReceived` | Every valid delivery. Has `job` and `delivery`, the ID of the delivery. |
| `CompressionCompleted` | The job is completed. Has `job`. |
| `CompressionFailed` | The job failed. Has `job`; the reason is in `$job->error`. |

Do slow work, such as downloading the result, in a queued listener, so that the API gets its answer quickly.

What the route does for you:

- **Address.** `POST /compressor/webhook`, named `compressor.webhook`. Change it with `COMPRESSOR_WEBHOOK_PATH`, or set `compressor.webhook.path` to `null` to register no route.
- **Signature.** A delivery with a missing, wrong or old signature is answered with `403`. Without `COMPRESSOR_WEBHOOK_SECRET` nothing is accepted.
- **No CSRF setup.** The route is registered outside the `web` middleware group, so there is nothing to exclude.
- **Duplicates.** The API may deliver more than once. A delivery that was already received is acknowledged and ignored, using your cache. Turn this off with `compressor.webhook.deduplicate`.

The API can only reach a public `https` address. During development, expose the application through a tunnel and set `COMPRESSOR_WEBHOOK_URL` to its address; `'webhook' => true` then uses it.

To handle deliveries in your own controller, `Compressor::verifyWebhook($request->getContent(), $request->header('Compressor-Signature'))` returns the job or throws `Compressor\Exception\WebhookVerificationException`.

## Errors

A call returns a value or throws. The exceptions are those of the PHP SDK, all extending `Compressor\Exception\CompressorException`:

```php
use Compressor\Exception\ApiException;
use Compressor\Exception\QuotaExceededException;
use Compressor\Exception\ValidationException;

try {
    Compressor::disk('s3')->compress('avatars/42.jpg', $options);
} catch (ValidationException $e) {
    foreach ($e->errors as $error) {
        logger()->warning("{$error['field']}: {$error['message']}");
    }
} catch (QuotaExceededException $e) {
    // The quota is used up
} catch (ApiException $e) {
    logger()->error($e->getMessage(), ['code' => $e->errorCode, 'request' => $e->requestId]);
}
```

The [PHP SDK README](https://github.com/compressor-app/compressor-php#errors) lists every exception. `disk()->compress()` also throws `Illuminate\Contracts\Filesystem\FileNotFoundException` when the file is not on the disk.

When the facade is imported as `Compressor`, import the classes of the SDK by their full name, as above: `Compressor\Exception\…` would otherwise be read as a class under the facade.

## Testing

`Compressor::fake()` replaces the API for the rest of a test. No request leaves the application; uploads and fetches are recorded and answered with a completed job, which can be downloaded like a real one.

```php
use Compressor\Laravel\Facades\Compressor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

public function test_an_avatar_is_compressed(): void
{
    Storage::fake('s3');
    Compressor::fake();

    $this->post('/avatar', ['photo' => UploadedFile::fake()->image('me.jpg')]);

    Compressor::assertCompressed('avatars/1.jpg', 's3');
}
```

| Assertion | |
| --- | --- |
| `assertUploaded($filter = null, $times = null)` | A file was uploaded. The filter is a file name, or a closure receiving the file name, the options and the contents. |
| `assertNotUploaded($filter = null)` | |
| `assertFetched($filter = null, $times = null)` | A URL was fetched. The filter is a URL, or a closure receiving the URL and the options. |
| `assertNotFetched($filter = null)` | |
| `assertCompressed($path, $disk = null)` | A file on a disk went through `disk()->compress()`. |
| `assertNotCompressed($path, $disk = null)` | |
| `assertSentCount($count)` | Uploads and fetches in total. |
| `assertNothingSent()` | |

```php
Compressor::assertUploaded(fn (string $filename, array $options, string $contents) =>
    $filename === 'me.jpg' && $options['image']['output']['format'] === 'webp');
```

By default the result of a fake job has the content of the input, so nothing is saved and a file on a disk is left as it is. To decide what comes back, give `fake()` one response per call, in order. A response is an array of job fields to override, with `contents` for the file itself, or an exception to throw:

```php
use Compressor\Exception\QuotaExceededException;

Compressor::fake([
    ['contents' => 'smaller bytes'],
    ['status' => 'failed', 'error' => ['code' => 'processing_failed', 'message' => 'Damaged file']],
    new QuotaExceededException('Quota used up', 402, 'quota_exceeded'),
]);
```

Queued compressions are ordinary jobs, so `Queue::fake()` and `Queue::assertPushed(CompressFile::class)` work as usual.

To test your webhook listeners, post a signed delivery to the route. The fake signs payloads with the configured secret:

```php
$payload = json_encode(['id' => 'job_1', 'status' => 'completed', 'url' => 'https://example.com/out.jpg']);

$this->call('POST', route('compressor.webhook'), content: $payload, server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_COMPRESSOR_SIGNATURE' => Compressor::fake()->webhookSignature($payload),
])->assertNoContent();
```

## Configuration

| Setting | Environment variable | Default |
| --- | --- | --- |
| `key` | `COMPRESSOR_API_KEY` | |
| `base_url` | `COMPRESSOR_BASE_URL` | `https://api.compressor.app` |
| `timeout` | `COMPRESSOR_TIMEOUT` | 630 seconds for uploads and fetches, 30 otherwise |
| `max_retries` | `COMPRESSOR_MAX_RETRIES` | `2` |
| `disk` | `COMPRESSOR_DISK` | The default disk of the application |
| `queue.connection` | `COMPRESSOR_QUEUE_CONNECTION` | The default connection |
| `queue.name` | `COMPRESSOR_QUEUE` | The default queue |
| `webhook.secret` | `COMPRESSOR_WEBHOOK_SECRET` | |
| `webhook.path` | `COMPRESSOR_WEBHOOK_PATH` | `compressor/webhook` |
| `webhook.url` | `COMPRESSOR_WEBHOOK_URL` | The URL of the route |
| `webhook.domain` | `COMPRESSOR_WEBHOOK_DOMAIN` | Any domain |
| `webhook.middleware` | | `[]`, added after the signature check |
| `webhook.tolerance` | | `300` seconds |
| `webhook.deduplicate` | | `true` |

`php artisan about` shows whether the key and the signing secret are set.

## Support

Questions and bug reports are welcome in this repository's issues, or through the [Help Center](https://compressor.app/help). When reporting a failed request, include the request ID from the exception.

## License

MIT. See [LICENSE](LICENSE).
