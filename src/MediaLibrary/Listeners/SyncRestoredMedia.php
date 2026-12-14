<?php

declare(strict_types=1);

namespace Compressor\Laravel\MediaLibrary\Listeners;

use Compressor\Laravel\Events\FileRestored;
use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * When the original of a media item is restored, the item gets its size
 * back and no longer says it was compressed.
 */
class SyncRestoredMedia
{
    public function __construct(protected MediaLibrary $mediaLibrary) {}

    public function handle(FileRestored $event): void
    {
        // The media library can be installed without being used: then there is no table to look in.
        $candidates = rescue(
            fn () => $this->mediaLibrary->model()::query()
                ->where('disk', $event->disk)
                ->where('file_name', basename($event->path))
                ->get(),
            [],
            false,
        );

        foreach ($candidates as $media) {
            /** @var Media $media */
            if ($media->getPathRelativeToRoot() !== $event->path) {
                continue;
            }

            $media->forgetCustomProperty(MediaLibrary::property());
            $media->size = $event->size;
            $media->save();
        }
    }
}
