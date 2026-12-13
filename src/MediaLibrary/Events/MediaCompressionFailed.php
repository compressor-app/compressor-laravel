<?php

declare(strict_types=1);

namespace Compressor\Laravel\MediaLibrary\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A file of a media item could not be compressed. The file is as it was.
 */
class MediaCompressionFailed
{
    use Dispatchable;

    /**
     * @param  int|string  $mediaId  The key of the media item.
     * @param  string|null  $conversion  The name of the conversion, or null for the original.
     */
    public function __construct(
        public int|string $mediaId,
        public ?string $conversion,
        public ?\Throwable $exception,
    ) {}
}
