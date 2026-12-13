<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests\MediaLibrary\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Post extends Model implements HasMedia
{
    use InteractsWithMedia;

    /** Whether the "thumb" conversion is made on the queue. */
    public static bool $queued = false;

    protected $guarded = [];

    public function registerMediaConversions(?Media $media = null): void
    {
        $conversion = $this->addMediaConversion('thumb')->width(20)->performOnCollections('photos');

        static::$queued ? $conversion->queued() : $conversion->nonQueued();
    }
}
