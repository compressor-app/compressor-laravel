<?php

declare(strict_types=1);

namespace Compressor\Laravel\Events;

/**
 * A queued compression of a file on a disk failed for good.
 */
final class FileCompressionFailed
{
    public function __construct(
        public readonly string $disk,
        public readonly string $path,
        public readonly ?\Throwable $exception,
    ) {}
}
