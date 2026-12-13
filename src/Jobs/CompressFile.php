<?php

declare(strict_types=1);

namespace Compressor\Laravel\Jobs;

use Compressor\Laravel\Compressor;
use Compressor\Laravel\Events\FileCompressionFailed;
use Compressor\Laravel\Jobs\Concerns\FailsWithoutRetry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Compresses a file on a disk in the background. Dispatched by
 * Compressor::disk()->queue(), or directly: CompressFile::dispatch('s3', 'photos/1.jpg').
 */
class CompressFile implements ShouldQueue
{
    use FailsWithoutRetry;
    use Queueable;

    /** Attempts in total. Only failures that can pass are tried again. */
    public int $tries = 3;

    /** Seconds the job may run: the API can take 10 minutes for one file. */
    public int $timeout = 960;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $disk,
        public string $path,
        public array $options = [],
        public ?string $to = null,
        public ?string $toDisk = null,
    ) {
        $this->onConnection(config('compressor.queue.connection') ?: null);
        $this->onQueue(config('compressor.queue.name') ?: null);
    }

    public function handle(Compressor $compressor): void
    {
        $this->attempt(function () use ($compressor): void {
            $compressor->disk($this->disk)->compress($this->path, $this->options, $this->to, $this->toDisk);
        });
    }

    /**
     * Seconds to wait before each further attempt.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function failed(?\Throwable $exception): void
    {
        event(new FileCompressionFailed($this->disk, $this->path, $exception));
    }
}
