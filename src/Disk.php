<?php

declare(strict_types=1);

namespace Compressor\Laravel;

use Compressor\Exception\CompressorException;
use Compressor\FileInput;
use Compressor\Job;
use Compressor\Laravel\Jobs\CompressFile;
use Compressor\Laravel\Models\Compression;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Bus\PendingDispatch;

/**
 * Compresses files on a filesystem disk: Compressor::disk('s3').
 */
class Disk
{
    public function __construct(
        protected Compressor $compressor,
        protected Factory $filesystems,
        protected string $name,
    ) {}

    /**
     * The name of the disk.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Compresses a file on the disk and writes the result back.
     *
     * Without "to", the result replaces the file. When the options convert it
     * to another format, the result is written next to it under the new
     * extension and the original is kept. A result that is not smaller than
     * the file it would replace is not written.
     *
     * @param  array<string, mixed>  $options  The settings of the API: image, video, audio, document.
     * @param  string|null  $to  Where to write the result.
     * @param  string|null  $toDisk  The disk to write the result to. Defaults to this disk.
     *
     * @throws FileNotFoundException When the file is not on the disk.
     * @throws CompressorException
     */
    public function compress(string $path, array $options = [], ?string $to = null, ?string $toDisk = null): CompressedFile
    {
        foreach (['async', 'webhook', 'store'] as $key) {
            if (! empty($options[$key])) {
                throw new \InvalidArgumentException(sprintf(
                    'The "%s" option cannot be used with Compressor::disk(): the result is written back to the disk. '
                    .'Use queue() to compress in the background, or Compressor::upload() for full control.',
                    $key,
                ));
            }
        }

        try {
            return $this->run($path, $options, $to, $toDisk);
        } catch (\Throwable $exception) {
            $this->compressor->history()->failed($this->name, $path, $exception);

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function run(string $path, array $options, ?string $to, ?string $toDisk): CompressedFile
    {
        $source = $this->filesystems->disk($this->name);
        $stream = $source->readStream($path);

        if (! is_resource($stream)) {
            throw new FileNotFoundException(sprintf('File "%s" was not found on the disk "%s".', $path, $this->name));
        }

        try {
            $job = $this->compressor->upload(FileInput::fromStream($stream, basename($path)), $options);
        } finally {
            // The upload may have closed it already.
            if (is_resource($stream)) { // @phpstan-ignore function.alreadyNarrowedType
                fclose($stream);
            }
        }

        $targetDisk = $toDisk ?? $this->name;
        $targetPath = $to ?? $this->targetPath($path, $job);
        $replaces = $targetDisk === $this->name && $targetPath === $path;

        $written = ! ($replaces && ($job->savedBytes ?? 0) <= 0);

        if ($written) {
            if ($replaces) {
                $this->compressor->history()->keepOriginal($this->name, $path);
            }

            $this->write($source, $path, $this->filesystems->disk($targetDisk), $targetPath, $job);
        }

        $file = new CompressedFile($targetDisk, $targetPath, $this->name, $path, $job, $written);

        $this->compressor->history()->record($file);
        $this->compressor->compressed($file);

        return $file;
    }

    /**
     * Compresses a file on the disk in a queued job. Takes the arguments of
     * compress(). Listen for the FileCompressed event to act on the result.
     *
     * @param  array<string, mixed>  $options
     */
    public function queue(string $path, array $options = [], ?string $to = null, ?string $toDisk = null): PendingDispatch
    {
        $this->compressor->history()->queued($this->name, $path);

        return CompressFile::dispatch($this->name, $path, $options, $to, $toDisk);
    }

    /**
     * What is recorded about a file: its status, the sizes before and after,
     * and whether its original is kept. Null for a file that was never
     * compressed, and when the history is off.
     */
    public function history(string $path): ?Compression
    {
        return $this->compressor->history()->find($this->name, $path);
    }

    /**
     * Puts a compressed file back to the original that was kept.
     *
     * @return bool False when no original is kept, or the file changed since it was compressed.
     */
    public function restore(string $path): bool
    {
        $record = $this->history($path);

        return $record !== null && $this->compressor->history()->restore($record);
    }

    /**
     * The path with the extension of the result, when the format changed.
     */
    protected function targetPath(string $path, Job $job): string
    {
        $from = $job->input['format'] ?? null;
        $to = $job->output['format'] ?? null;

        if (! is_string($from) || ! is_string($to) || $from === $to) {
            return $path;
        }

        $extension = pathinfo((string) ($job->output['name'] ?? ''), PATHINFO_EXTENSION) ?: $to;
        $current = pathinfo($path, PATHINFO_EXTENSION);

        $base = $current === '' ? $path : substr($path, 0, -strlen($current) - 1);

        return $base.'.'.$extension;
    }

    protected function write(Filesystem $source, string $path, Filesystem $target, string $targetPath, Job $job): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'compressor');

        if ($temporary === false) {
            throw new \RuntimeException('Could not create a temporary file for the download.');
        }

        try {
            $job->download($temporary);

            $stream = fopen($temporary, 'rb');

            if ($stream === false) {
                throw new \RuntimeException('Could not read the downloaded file.');
            }

            try {
                $ok = $target->writeStream($targetPath, $stream, $this->writeOptions($source, $path));
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if ($ok === false) {
                throw new \RuntimeException(sprintf('Could not write "%s" to the disk.', $targetPath));
            }
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * The result keeps the visibility of the original.
     *
     * @return array<string, mixed>
     */
    protected function writeOptions(Filesystem $source, string $path): array
    {
        try {
            return ['visibility' => $source->getVisibility($path)];
        } catch (\Throwable) {
            return [];
        }
    }
}
