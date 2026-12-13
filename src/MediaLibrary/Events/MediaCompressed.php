<?php

declare(strict_types=1);

namespace Compressor\Laravel\MediaLibrary\Events;

use Compressor\Laravel\CompressedFile;
use Illuminate\Foundation\Events\Dispatchable;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * A file of a media item was compressed: its original, or one conversion.
 */
class MediaCompressed
{
    use Dispatchable;

    /**
     * @param  string|null  $conversion  The name of the conversion, or null for the original.
     * @param  CompressedFile  $file  The result. "written" is false when it was not smaller and the file was left as it is.
     */
    public function __construct(
        public Media $media,
        public ?string $conversion,
        public CompressedFile $file,
    ) {}
}
