<?php

declare(strict_types=1);

namespace Compressor\Laravel\MediaLibrary\Jobs;

use Compressor\Laravel\CompressedFile;
use Compressor\Laravel\Compressor;
use Compressor\Laravel\Jobs\Concerns\FailsWithoutRetry;
use Compressor\Laravel\MediaLibrary\Events\MediaCompressed;
use Compressor\Laravel\MediaLibrary\Events\MediaCompressionFailed;
use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Conversions\Conversion;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Conversions\ImageGenerators\ImageGeneratorFactory;
use Spatie\MediaLibrary\MediaCollections\Exceptions\InvalidConversion;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Compresses one file of a media item where it is stored: the original, or
 * one conversion. The file keeps its name and its place.
 *
 * The original is compressed after its conversions, so that they are made
 * from the file as it was uploaded.
 */
class CompressMedia implements ShouldQueue
{
    use FailsWithoutRetry;
    use Queueable;

    /** Seconds between two looks at the conversions of an original. */
    protected const WAIT_STEP = 15;

    /** Attempts in total. Only failures that can pass are tried again. */
    public int $tries = 3;

    /** Seconds the job may run: the API can take 10 minutes for one file. */
    public int $timeout = 960;

    /**
     * @param  int|string  $mediaId  The key of the media item.
     * @param  string|null  $conversion  The name of the conversion, or null for the original.
     * @param  string|null  $database  The database connection of the media item, when it is not the default one.
     * @param  int|null  $waitUntil  For an original: the time until which it waits for its conversions. Null to not wait.
     */
    public function __construct(
        public int|string $mediaId,
        public ?string $conversion = null,
        public ?string $database = null,
        public ?int $waitUntil = null,
    ) {
        $this->onConnection(config('compressor.queue.connection') ?: null);
        $this->onQueue(config('compressor.queue.name') ?: null);
    }

    /**
     * Dispatches the job for a media item.
     */
    public static function forMedia(Media $media, ?string $conversion = null, ?int $waitUntil = null): PendingDispatch
    {
        return static::dispatch($media->getKey(), $conversion, $media->getConnectionName(), $waitUntil);
    }

    public function handle(Compressor $compressor, MediaLibrary $mediaLibrary): void
    {
        $media = $this->media($mediaLibrary);

        // Deleted in the meantime.
        if ($media === null) {
            return;
        }

        if ($this->shouldWait($media)) {
            static::dispatch($this->mediaId, $this->conversion, $this->database, $this->waitUntil)
                ->delay(min(self::WAIT_STEP, (int) $this->waitUntil - time()));

            return;
        }

        $this->attempt(function () use ($compressor, $mediaLibrary, $media): void {
            try {
                $path = $media->getPathRelativeToRoot($this->conversion ?? '');
            } catch (InvalidConversion $e) {
                // The conversion is no longer registered on the model.
                $this->fail($e);

                return;
            }

            $disk = $this->conversion === null ? $media->disk : ($media->conversions_disk ?: $media->disk);

            $file = $compressor->disk($disk)->compress($path, $mediaLibrary->options(), to: $path);

            $this->record($media, $file);

            if ($this->conversion !== null) {
                // A conversion is made in a queued job, where nobody is the current owner.
                $compressor->history()->inheritOwner($disk, $path, $media->disk, $media->getPathRelativeToRoot());
            }

            event(new MediaCompressed($media, $this->conversion, $file));
        });
    }

    /**
     * Seconds to wait before each further attempt.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function failed(?\Throwable $exception): void
    {
        event(new MediaCompressionFailed($this->mediaId, $this->conversion, $exception));
    }

    protected function media(MediaLibrary $mediaLibrary): ?Media
    {
        return $mediaLibrary->model()::on($this->database)->find($this->mediaId);
    }

    /**
     * An original waits while conversions are still to be made from it. On
     * the sync queue there is nothing to wait for: they are made right after.
     */
    protected function shouldWait(Media $media): bool
    {
        if ($this->conversion !== null || $this->waitUntil === null || $this->waitUntil <= time()) {
            return false;
        }

        if ($this->job instanceof SyncJob) {
            return false;
        }

        if (ImageGeneratorFactory::forMedia($media) === null) {
            return false;
        }

        return ConversionCollection::createForMedia($media)
            ->filter(fn (Conversion $conversion): bool => $conversion->shouldBePerformedOn($media->collection_name))
            ->contains(fn (Conversion $conversion): bool => ! $media->hasGeneratedConversion($conversion->getName()));
    }

    /**
     * Writes the bytes saved, and the new size of an original, to the media
     * item. Under a lock: the jobs of one media item can run side by side.
     */
    protected function record(Media $media, CompressedFile $file): void
    {
        $media->getConnection()->transaction(function () use ($media, $file): void {
            /** @var Media|null $locked */
            $locked = $media->newQuery()->lockForUpdate()->find($media->getKey());

            if ($locked === null) {
                return;
            }

            $locked->setCustomProperty(MediaLibrary::property($this->conversion), $file->savedBytes());

            if ($this->conversion === null && $file->written) {
                $locked->size = Storage::disk($file->disk)->size($file->path);
            }

            $locked->save();

            $media->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
