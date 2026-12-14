<?php

declare(strict_types=1);

namespace Compressor\Laravel;

use Compressor\Account;
use Compressor\Client;
use Compressor\Clock;
use Compressor\Exception\CompressorException;
use Compressor\Exception\WebhookVerificationException;
use Compressor\FileInput;
use Compressor\Job;
use Compressor\Laravel\Events\FileCompressed;
use Compressor\Service\JobsService;
use Compressor\Webhook;
use GuzzleHttp\ClientInterface;
use Illuminate\Contracts\Foundation\Application;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The Compressor API inside a Laravel application. Usually reached through
 * the Compressor facade.
 */
class Compressor
{
    protected ?Client $client = null;

    public function __construct(protected Application $app) {}

    /**
     * The client of the PHP SDK, configured from config/compressor.php.
     *
     * @throws CompressorException When no API key is configured.
     */
    public function client(): Client
    {
        return $this->client ??= $this->makeClient();
    }

    /**
     * Uploads a file and processes it. Returns the completed job, unless
     * the options set "async" or a "webhook".
     *
     * The file is a path, an uploaded file from a request, a stream resource,
     * a PSR-7 stream or a FileInput.
     *
     * @param  string|resource|\SplFileInfo|StreamInterface|FileInput  $file
     * @param  array<string, mixed>  $options  The settings of the API: image, video, audio, document, store, webhook, async.
     * @param  array<string, mixed>  $requestOptions  filename, idempotencyKey, timeout and maxRetries for this call.
     */
    public function upload(mixed $file, array $options = [], array $requestOptions = []): Job
    {
        return $this->client()->upload($this->input($file), $this->options($options), $requestOptions);
    }

    /**
     * Has the API download a file from a public URL and process it.
     *
     * @param  array<string, mixed>  $options  The settings of the API, plus "headers" sent to the origin.
     * @param  array<string, mixed>  $requestOptions  idempotencyKey, timeout and maxRetries for this call.
     */
    public function fetch(string $url, array $options = [], array $requestOptions = []): Job
    {
        return $this->client()->fetch($url, $this->options($options), $requestOptions);
    }

    /**
     * Reads and waits for jobs: jobs()->get($id), jobs()->wait($id).
     */
    public function jobs(): JobsService
    {
        return $this->client()->jobs;
    }

    /**
     * The account behind the API key, with what is left of its quota.
     */
    public function account(): Account
    {
        return $this->client()->account->get();
    }

    /**
     * Compresses files where they are stored: on a filesystem disk.
     */
    public function disk(?string $name = null): Disk
    {
        $name ??= $this->config('disk') ?: $this->app->make('config')->get('filesystems.default');

        return new Disk($this, $this->app->make('filesystem'), (string) $name);
    }

    /**
     * What was compressed: the savings, and the originals that are kept.
     */
    public function history(): History
    {
        return $this->app->make(History::class);
    }

    /**
     * The address the API posts webhook deliveries to.
     *
     * @throws \LogicException When there is neither a webhook route nor a configured URL.
     */
    public function webhookUrl(): string
    {
        $url = $this->config('webhook.url');

        if (is_string($url) && $url !== '') {
            return $url;
        }

        $routes = $this->app->make('router')->getRoutes();

        if (! $routes->hasNamedRoute('compressor.webhook')) {
            throw new \LogicException(
                'There is no webhook URL: the webhook route is disabled. Set compressor.webhook.url or compressor.webhook.path.',
            );
        }

        return $this->app->make('url')->route('compressor.webhook');
    }

    /**
     * Checks the signature of a webhook delivery and returns its job. The
     * package's own route does this for you.
     *
     * @throws WebhookVerificationException
     */
    public function verifyWebhook(string $payload, string $signatureHeader): Job
    {
        $secret = $this->config('webhook.secret');

        if (! is_string($secret) || $secret === '') {
            throw new \LogicException(
                'The webhook signing secret is not set. Add COMPRESSOR_WEBHOOK_SECRET to your environment.',
            );
        }

        return Webhook::verify($payload, $signatureHeader, $secret, (int) $this->config('webhook.tolerance', Webhook::DEFAULT_TOLERANCE));
    }

    /**
     * Called by Disk after a file was compressed.
     *
     * @internal
     */
    public function compressed(CompressedFile $file): void
    {
        $this->app->make('events')->dispatch(new FileCompressed($file));
    }

    protected function makeClient(?ClientInterface $http = null, ?Clock $clock = null): Client
    {
        $key = $this->config('key');

        if (! is_string($key) || $key === '') {
            throw new CompressorException(
                'The Compressor API key is not set. Add COMPRESSOR_API_KEY to your environment, '
                .'or set compressor.key in config/compressor.php.',
            );
        }

        $timeout = $this->config('timeout');

        return new Client(
            apiKey: $key,
            baseUrl: $this->config('base_url') ?: null,
            timeout: is_numeric($timeout) ? (float) $timeout : null,
            maxRetries: (int) $this->config('max_retries', Client::DEFAULT_MAX_RETRIES),
            httpClient: $http,
            clock: $clock,
        );
    }

    /**
     * Turns the files Laravel hands out into something the SDK accepts.
     */
    protected function input(mixed $file): mixed
    {
        if ($file instanceof \SplFileInfo) {
            $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : $file->getFilename();
            $path = $file->getRealPath();

            return FileInput::fromPath($path === false ? $file->getPathname() : $path, $name === '' ? null : $name);
        }

        return $file;
    }

    /**
     * "webhook" => true stands for the webhook route of the application.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function options(array $options): array
    {
        if (($options['webhook'] ?? null) === true) {
            $options['webhook'] = ['url' => $this->webhookUrl()];
        } elseif (($options['webhook'] ?? null) === false) {
            unset($options['webhook']);
        }

        return $options;
    }

    protected function config(string $key, mixed $default = null): mixed
    {
        return $this->app->make('config')->get('compressor.'.$key, $default);
    }
}
