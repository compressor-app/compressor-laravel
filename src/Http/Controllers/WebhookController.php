<?php

declare(strict_types=1);

namespace Compressor\Laravel\Http\Controllers;

use Compressor\Job;
use Compressor\Laravel\Events\CompressionCompleted;
use Compressor\Laravel\Events\CompressionFailed;
use Compressor\Laravel\Events\WebhookReceived;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives webhook deliveries and turns them into events.
 */
class WebhookController
{
    /** The API may deliver again for a day; remember deliveries a little longer. */
    protected const REMEMBER_SECONDS = 172800;

    public function __invoke(Request $request, Dispatcher $events, Cache $cache, Config $config): Response
    {
        /** @var Job $job */
        $job = $request->attributes->get('compressor.job');

        $delivery = $request->header('Compressor-Delivery');
        $delivery = is_string($delivery) && $delivery !== '' ? $delivery : null;

        // A delivery can arrive more than once. Only the first one counts.
        if ($delivery !== null
            && $config->get('compressor.webhook.deduplicate', true)
            && ! $cache->add('compressor:webhook:'.hash('sha256', $delivery), true, self::REMEMBER_SECONDS)) {
            return new Response('', 204);
        }

        $events->dispatch(new WebhookReceived($job, $delivery));

        if ($job->status === Job::STATUS_COMPLETED) {
            $events->dispatch(new CompressionCompleted($job));
        } elseif ($job->status === Job::STATUS_FAILED) {
            $events->dispatch(new CompressionFailed($job));
        }

        return new Response('', 204);
    }
}
