<?php

declare(strict_types=1);

namespace Compressor\Laravel\Events;

use Compressor\Laravel\CompressedFile;

/**
 * A file on a disk was compressed, directly or in a queued job.
 */
final class FileCompressed
{
    public function __construct(public readonly CompressedFile $file) {}
}
