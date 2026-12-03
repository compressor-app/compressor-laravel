<?php

declare(strict_types=1);

namespace Compressor\Laravel\Events;

use Compressor\Job;

/**
 * A webhook delivery reported a completed job.
 */
final class CompressionCompleted
{
    public function __construct(public readonly Job $job) {}
}
