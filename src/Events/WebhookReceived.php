<?php

declare(strict_types=1);

namespace Compressor\Laravel\Events;

use Compressor\Job;

/**
 * A webhook delivery arrived and its signature was valid.
 */
final class WebhookReceived
{
    /**
     * @param  Job  $job  The job of the delivery: completed or failed.
     * @param  string|null  $delivery  The ID of the delivery, from the Compressor-Delivery header.
     */
    public function __construct(
        public readonly Job $job,
        public readonly ?string $delivery = null,
    ) {}
}
