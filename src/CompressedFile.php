<?php

declare(strict_types=1);

namespace Compressor\Laravel;

use Compressor\Job;
use Illuminate\Support\Facades\Storage;

/**
 * The result of compressing a file on a disk.
 */
final class CompressedFile
{
    /**
     * @param  string  $disk  The disk the result is on.
     * @param  string  $path  The path of the result.
     * @param  string  $sourceDisk  The disk of the original.
     * @param  string  $sourcePath  The path of the original. Equal to $path when the file was replaced.
     * @param  Job  $job  The job, with the sizes and formats before and after.
     * @param  bool  $written  False when the result was not smaller, and the original was left as it is.
     */
    public function __construct(
        public readonly string $disk,
        public readonly string $path,
        public readonly string $sourceDisk,
        public readonly string $sourcePath,
        public readonly Job $job,
        public readonly bool $written,
    ) {}

    /**
     * Whether the result took the place of the original.
     */
    public function replacedOriginal(): bool
    {
        return $this->written && $this->disk === $this->sourceDisk && $this->path === $this->sourcePath;
    }

    /**
     * Bytes saved. Zero when the result was not written.
     */
    public function savedBytes(): int
    {
        return $this->written ? (int) $this->job->savedBytes : 0;
    }

    /**
     * Share of the original size that was saved, in percent with one decimal.
     */
    public function savedPercent(): float
    {
        return $this->written ? (float) $this->job->savedPercent : 0.0;
    }

    /**
     * The public URL of the result, as Storage::url() gives it.
     */
    public function url(): string
    {
        return Storage::disk($this->disk)->url($this->path);
    }
}
