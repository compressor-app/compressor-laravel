<?php

declare(strict_types=1);

namespace Compressor\Laravel\Testing;

use Compressor\Client;
use Compressor\Clock;
use Compressor\FileInput;
use Compressor\Job;
use Compressor\Laravel\CompressedFile;
use Compressor\Laravel\Compressor;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Mime\MimeTypes;

/**
 * Stands in for the Compressor API in tests: Compressor::fake().
 *
 * Nothing leaves the application. Uploads and fetches are recorded and
 * answered with a completed job whose file can be downloaded like a real one.
 */
class CompressorFake extends Compressor
{
    protected const BASE_URL = 'https://compressor.test';

    /** @var array<int, array{filename: string, contents: string, options: array<string, mixed>, requestOptions: array<string, mixed>}> */
    protected array $uploads = [];

    /** @var array<int, array{url: string, options: array<string, mixed>, requestOptions: array<string, mixed>}> */
    protected array $fetches = [];

    /** @var array<int, CompressedFile> */
    protected array $compressed = [];

    /** @var array<string, array<string, mixed>> Jobs by ID, as the API would return them. */
    protected array $jobs = [];

    /** @var array<string, string> Result files by job ID. */
    protected array $files = [];

    /** @var array{filename: string, contents: string, options: array<string, mixed>}|null */
    protected ?array $pending = null;

    /**
     * @param  array<int, array<string, mixed>|\Throwable>  $responses
     */
    public function __construct(Application $app, protected array $responses = [])
    {
        parent::__construct($app);
    }

    public function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: 'fake-key',
            baseUrl: self::BASE_URL,
            maxRetries: 0,
            httpClient: new GuzzleClient(['handler' => fn (RequestInterface $request): PromiseInterface => Create::promiseFor($this->respond($request))]),
            clock: new class implements Clock
            {
                private float $now = 0.0;

                public function now(): float
                {
                    return $this->now;
                }

                public function sleep(float $seconds): void
                {
                    $this->now += $seconds;
                }
            },
        );
    }

    public function upload(mixed $file, array $options = [], array $requestOptions = []): Job
    {
        $input = FileInput::from($this->input($file));
        $filename = is_string($requestOptions['filename'] ?? null) ? $requestOptions['filename'] : $input->filename();
        $contents = (string) $input->open();
        $options = $this->options($options);

        $this->uploads[] = compact('filename', 'contents', 'options', 'requestOptions');

        $this->throwIfNextIsAnException();
        $this->pending = compact('filename', 'contents', 'options');

        return $this->client()->upload(FileInput::fromBytes($contents, $filename), $options, $requestOptions);
    }

    public function fetch(string $url, array $options = [], array $requestOptions = []): Job
    {
        $options = $this->options($options);

        $this->fetches[] = compact('url', 'options', 'requestOptions');

        $this->throwIfNextIsAnException();

        $this->pending = [
            'filename' => basename((string) parse_url($url, PHP_URL_PATH)) ?: 'file',
            'contents' => 'The fake content of '.$url,
            'options' => $options,
        ];

        return $this->client()->fetch($url, $options, $requestOptions);
    }

    public function compressed(CompressedFile $file): void
    {
        $this->compressed[] = $file;

        parent::compressed($file);
    }

    /**
     * The Compressor-Signature header for a webhook payload, to post a
     * delivery to the webhook route in a test.
     */
    public function webhookSignature(string $payload, ?string $secret = null, ?int $timestamp = null): string
    {
        $secret ??= (string) $this->config('webhook.secret');
        $timestamp ??= time();

        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp.'.'.$payload, $secret));
    }

    /**
     * Asserts a file was uploaded. The filter is a file name, or a closure
     * that receives the file name, the options and the contents.
     *
     * @param  string|(callable(string, array<string, mixed>, string): bool)|null  $filter
     */
    public function assertUploaded(string|callable|null $filter = null, ?int $times = null): void
    {
        $count = count($this->uploaded($filter));

        if ($times !== null) {
            Assert::assertSame($times, $count, sprintf('Expected %d matching uploads, found %d.', $times, $count));

            return;
        }

        Assert::assertGreaterThan(0, $count, 'No matching file was uploaded to Compressor.');
    }

    /**
     * @param  string|(callable(string, array<string, mixed>, string): bool)|null  $filter
     */
    public function assertNotUploaded(string|callable|null $filter = null): void
    {
        Assert::assertCount(0, $this->uploaded($filter), 'An unexpected file was uploaded to Compressor.');
    }

    /**
     * Asserts a URL was fetched. The filter is a URL, or a closure that
     * receives the URL and the options.
     *
     * @param  string|(callable(string, array<string, mixed>): bool)|null  $filter
     */
    public function assertFetched(string|callable|null $filter = null, ?int $times = null): void
    {
        $count = count($this->fetched($filter));

        if ($times !== null) {
            Assert::assertSame($times, $count, sprintf('Expected %d matching fetches, found %d.', $times, $count));

            return;
        }

        Assert::assertGreaterThan(0, $count, 'No matching URL was fetched by Compressor.');
    }

    /**
     * @param  string|(callable(string, array<string, mixed>): bool)|null  $filter
     */
    public function assertNotFetched(string|callable|null $filter = null): void
    {
        Assert::assertCount(0, $this->fetched($filter), 'An unexpected URL was fetched by Compressor.');
    }

    /**
     * Asserts a file on a disk was compressed with Compressor::disk().
     */
    public function assertCompressed(string $path, ?string $disk = null): void
    {
        Assert::assertNotEmpty(
            $this->compressedOn($path, $disk),
            sprintf('The file "%s" was not compressed%s.', $path, $disk === null ? '' : ' on the disk "'.$disk.'"'),
        );
    }

    public function assertNotCompressed(string $path, ?string $disk = null): void
    {
        Assert::assertEmpty(
            $this->compressedOn($path, $disk),
            sprintf('The file "%s" was compressed%s.', $path, $disk === null ? '' : ' on the disk "'.$disk.'"'),
        );
    }

    /**
     * Asserts how many uploads and fetches were made in total.
     */
    public function assertSentCount(int $count): void
    {
        $sent = count($this->uploads) + count($this->fetches);

        Assert::assertSame($count, $sent, sprintf('Expected %d requests to Compressor, found %d.', $count, $sent));
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    /**
     * @param  string|(callable(string, array<string, mixed>, string): bool)|null  $filter
     * @return array<int, array{filename: string, contents: string, options: array<string, mixed>, requestOptions: array<string, mixed>}>
     */
    public function uploaded(string|callable|null $filter = null): array
    {
        return array_values(array_filter($this->uploads, fn (array $upload): bool => match (true) {
            $filter === null => true,
            is_string($filter) => $upload['filename'] === $filter,
            default => (bool) $filter($upload['filename'], $upload['options'], $upload['contents']),
        }));
    }

    /**
     * @param  string|(callable(string, array<string, mixed>): bool)|null  $filter
     * @return array<int, array{url: string, options: array<string, mixed>, requestOptions: array<string, mixed>}>
     */
    public function fetched(string|callable|null $filter = null): array
    {
        return array_values(array_filter($this->fetches, fn (array $fetch): bool => match (true) {
            $filter === null => true,
            is_string($filter) => $fetch['url'] === $filter,
            default => (bool) $filter($fetch['url'], $fetch['options']),
        }));
    }

    /**
     * @return array<int, CompressedFile>
     */
    protected function compressedOn(string $path, ?string $disk): array
    {
        return array_values(array_filter(
            $this->compressed,
            fn (CompressedFile $file): bool => $file->sourcePath === $path && ($disk === null || $file->sourceDisk === $disk),
        ));
    }

    protected function throwIfNextIsAnException(): void
    {
        if (($this->responses[0] ?? null) instanceof \Throwable) {
            throw array_shift($this->responses);
        }
    }

    /**
     * Answers a request of the SDK the way the API would.
     */
    protected function respond(RequestInterface $request): Response
    {
        $path = $request->getUri()->getPath();

        if ($request->getMethod() === 'POST' && in_array($path, ['/v1/upload', '/v1/fetch'], true)) {
            return $this->submit();
        }

        if ($path === '/v1/account') {
            return $this->json(200, [
                'success' => true,
                'id' => (string) Str::uuid(),
                'account' => ['id' => 'fake-account', 'max_file_size' => null],
                'key' => ['name' => 'Fake key', 'prefix' => 'fakekey0'],
                'quota' => ['limit' => 1000000000, 'used' => 0, 'remaining' => 1000000000, 'resets_at' => null],
            ]);
        }

        if (str_starts_with($path, '/v1/jobs/')) {
            $id = rawurldecode(substr($path, 9));

            return isset($this->jobs[$id])
                ? $this->json(200, $this->jobs[$id])
                : $this->error(404, 'job_not_found', 'Job not found.');
        }

        if (str_starts_with($path, '/files/') && isset($this->files[substr($path, 7)])) {
            return new Response(200, ['Content-Type' => 'application/octet-stream'], $this->files[substr($path, 7)]);
        }

        return $this->error(404, 'not_found', 'Not found.');
    }

    protected function submit(): Response
    {
        $pending = $this->pending ?? ['filename' => 'file', 'contents' => '', 'options' => []];
        $this->pending = null;

        $overrides = array_shift($this->responses);
        $overrides = is_array($overrides) ? $overrides : [];

        $contents = (string) ($overrides['contents'] ?? $pending['contents']);
        unset($overrides['contents']);

        $id = (string) Str::uuid();
        $input = $this->describe($pending['filename'], $pending['contents']);
        $output = $this->describe($pending['filename'], $contents);

        // A requested output format shows in the result, as it would.
        $format = $pending['options'][$input['type']]['output']['format'] ?? null;

        if (is_string($format) && $format !== '' && $format !== $input['format']) {
            $output = $this->describe(pathinfo($pending['filename'], PATHINFO_FILENAME).'.'.$format, $contents);
        }

        $job = array_replace_recursive([
            'success' => true,
            'id' => $id,
            'status' => Job::STATUS_COMPLETED,
            'url' => self::BASE_URL.'/files/'.$id,
            'input' => $input,
            'output' => $output,
        ], $overrides);

        if ($job['status'] === Job::STATUS_FAILED) {
            $job = [
                'id' => $job['id'],
                'status' => Job::STATUS_FAILED,
                'error' => ($job['error'] ?? []) + ['code' => 'processing_failed', 'message' => 'The file could not be processed.'],
            ];
        }

        $this->jobs[$job['id']] = $job;
        $this->files[$job['id']] = $contents;

        if (! empty($pending['options']['async']) || isset($pending['options']['webhook'])) {
            return $this->json(202, ['success' => true, 'id' => $job['id'], 'status' => Job::STATUS_ENQUEUED]);
        }

        if ($job['status'] === Job::STATUS_FAILED) {
            return $this->error(422, $job['error']['code'], $job['error']['message']);
        }

        return $this->json(200, array_diff_key($job, ['status' => true]));
    }

    /**
     * @return array{name: string, type: string, format: string, mime: string, size: int, sha1: string}
     */
    protected function describe(string $filename, string $contents): array
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mimes = MimeTypes::getDefault()->getMimeTypes($extension);

        $type = 'document';

        foreach (['image', 'video', 'audio'] as $kind) {
            foreach ($mimes as $candidate) {
                if (str_starts_with($candidate, $kind.'/')) {
                    $type = $kind;
                    $mime = $candidate;

                    break 2;
                }
            }
        }

        if (in_array($extension, ['zip', 'tar', 'gz', '7z', 'rar'], true)) {
            $type = 'archive';
        } elseif (in_array($extension, ['html', 'css', 'js', 'json', 'xml', 'svg'], true)) {
            $type = 'webfile';
        }

        $mime ??= $mimes[0] ?? 'application/octet-stream';

        return [
            'name' => $filename,
            'type' => $type,
            'format' => $extension === 'jpg' ? 'jpeg' : ($extension ?: 'bin'),
            'mime' => $mime,
            'size' => strlen($contents),
            'sha1' => sha1($contents),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    protected function error(int $status, string $code, string $message): Response
    {
        return $this->json($status, [
            'success' => false,
            'status' => $status,
            'code' => $code,
            'id' => (string) Str::uuid(),
            'message' => $message,
        ]);
    }
}
