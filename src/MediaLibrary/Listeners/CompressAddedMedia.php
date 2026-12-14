<?php

declare(strict_types=1);

namespace Compressor\Laravel\MediaLibrary\Listeners;

use Compressor\Laravel\History;
use Compressor\Laravel\MediaLibrary\Jobs\CompressMedia;
use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Illuminate\Contracts\Events\Dispatcher;
use Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;

/**
 * Queues the compression of a media item when it is added, and of each of
 * its conversions when it has been generated.
 */
class CompressAddedMedia
{
    public function __construct(protected MediaLibrary $mediaLibrary) {}

    public function added(MediaHasBeenAddedEvent $event): void
    {
        if (! $this->mediaLibrary->enabled() || ! $this->mediaLibrary->compresses($event->media)) {
            return;
        }

        // Recorded now, during the request, so that the file gets its owner.
        app(History::class)->queued($event->media->disk, $event->media->getPathRelativeToRoot());

        CompressMedia::forMedia($event->media, waitUntil: time() + $this->mediaLibrary->waitForConversions())
            ->afterCommit();
    }

    public function converted(ConversionHasBeenCompletedEvent $event): void
    {
        $conversion = $event->conversion->getName();

        if (! $this->mediaLibrary->enabled() || ! $this->mediaLibrary->compresses($event->media, $conversion)) {
            return;
        }

        CompressMedia::forMedia($event->media, $conversion)->afterCommit();
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            MediaHasBeenAddedEvent::class => 'added',
            ConversionHasBeenCompletedEvent::class => 'converted',
        ];
    }
}
