<?php

declare(strict_types=1);

namespace Compressor\Laravel\Events;

/**
 * A compressed file was put back to the original that was kept.
 */
final class FileRestored
{
    /**
     * @param  int  $size  The size of the file now, in bytes.
     */
    public function __construct(
        public readonly string $disk,
        public readonly string $path,
        public readonly int $size,
    ) {}
}
