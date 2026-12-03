<?php

declare(strict_types=1);

namespace Compressor\Laravel\Events;

use Compressor\Job;

/**
 * A webhook delivery reported a failed job. The reason is in $job->error.
 */
final class CompressionFailed
{
    public function __construct(public readonly Job $job) {}
}
