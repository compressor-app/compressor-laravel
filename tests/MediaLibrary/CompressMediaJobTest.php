<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests\MediaLibrary;

use Compressor\Exception\InternalServerException;
use Compressor\Exception\ValidationException;
use Compressor\Laravel\Compressor as CompressorManager;
use Compressor\Laravel\Facades\Compressor;
use Compressor\Laravel\MediaLibrary\Events\MediaCompressed;
use Compressor\Laravel\MediaLibrary\Events\MediaCompressionFailed;
use Compressor\Laravel\MediaLibrary\Jobs\CompressMedia;
use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Compressor\Laravel\Tests\MediaLibrary\Models\Post;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class CompressMediaJobTest extends MediaLibraryTestCase
{
    public function test_a_result_that_is_not_smaller_leaves_the_file_and_is_remembered(): void
    {
        $media = $this->stored();
        $before = Storage::disk('media')->get($media->getPathRelativeToRoot());
        Compressor::fake([['contents' => $before.' and more']]);
        Event::fake([MediaCompressed::class]);

        $this->handle(new CompressMedia($media->getKey()));

        $media->refresh();

        $this->assertSame($before, Storage::disk('media')->get($media->getPathRelativeToRoot()));
        $this->assertSame(strlen($before), $media->size);
        $this->assertSame(0, $media->getCustomProperty('compressor.original'));

        Event::assertDispatched(MediaCompressed::class, fn (MediaCompressed $event) => ! $event->file->written);
    }

    public function test_a_conversion_is_compressed_on_the_conversions_disk(): void
    {
        config(['media-library.disk_name' => 'media']);
        $media = Post::create()->addMediaFromString($this->jpeg())->usingFileName('photo.jpg')
            ->storingConversionsOnDisk('thumbs')->toMediaCollection('photos');
        $media = $this->quiet(fn () => $media->refresh());
        $size = $media->size;
        Compressor::fake([['contents' => 'tiny']]);

        $this->handle(new CompressMedia($media->getKey(), 'thumb'));

        $media->refresh();

        $this->assertSame('tiny', Storage::disk('thumbs')->get($media->getPathRelativeToRoot('thumb')));
        $this->assertSame($size, $media->size);
        $this->assertGreaterThan(0, $media->getCustomProperty('compressor.conversions.thumb'));
        $this->assertNull($media->getCustomProperty('compressor.original'));
    }

    public function test_the_settings_of_the_api_are_sent_along(): void
    {
        config(['compressor.media_library.options' => ['image' => ['compression' => 'ultra']]]);
        $media = $this->stored();
        Compressor::fake();

        $this->handle(new CompressMedia($media->getKey()));

        Compressor::assertUploaded(fn (string $filename, array $options) => $options === ['image' => ['compression' => 'ultra']]);
    }

    public function test_an_original_waits_for_the_conversions_that_are_still_to_be_made(): void
    {
        Post::$queued = true;
        Queue::fake();
        $media = $this->add();
        Compressor::fake();
        $this->travelTo(now());

        (new CompressMedia($media->getKey(), waitUntil: time() + 40))->handle(app(CompressorManager::class), app(MediaLibrary::class));

        Compressor::assertNothingSent();
        Queue::assertPushed(CompressMedia::class, fn (CompressMedia $job) => $job->mediaId === $media->getKey()
            && $job->conversion === null
            && $job->waitUntil === time() + 40
            && $job->delay === 15);
    }

    public function test_an_original_stops_waiting_when_the_time_is_up_or_the_conversions_are_there(): void
    {
        Post::$queued = true;
        Queue::fake();
        $media = $this->add();
        Compressor::fake();

        (new CompressMedia($media->getKey(), waitUntil: time() - 1))->handle(app(CompressorManager::class), app(MediaLibrary::class));

        Compressor::assertSentCount(1);

        $media->markAsConversionGenerated('thumb');

        (new CompressMedia($media->getKey(), waitUntil: time() + 40))->handle(app(CompressorManager::class), app(MediaLibrary::class));

        Compressor::assertSentCount(2);
    }

    public function test_a_file_without_conversions_does_not_wait(): void
    {
        Queue::fake();
        $media = $this->add('documents', 'a.pdf', '%PDF-1.4 a document');
        Compressor::fake();

        (new CompressMedia($media->getKey(), waitUntil: time() + 40))->handle(app(CompressorManager::class), app(MediaLibrary::class));

        Compressor::assertUploaded('a.pdf', 1);
    }

    public function test_a_media_item_that_was_deleted_is_skipped(): void
    {
        $media = $this->stored();
        $key = $media->getKey();
        $media->delete();
        Compressor::fake();

        $this->handle(new CompressMedia($key));

        Compressor::assertNothingSent();
    }

    public function test_options_that_convert_to_another_format_fail_the_job(): void
    {
        config(['compressor.media_library.options' => ['image' => ['output' => ['format' => 'webp']]]]);
        $media = $this->stored();
        Compressor::fake();

        $job = (new CompressMedia($media->getKey()))->withFakeQueueInteractions();
        $job->handle(app(CompressorManager::class), app(MediaLibrary::class));

        $job->assertFailed();
        Compressor::assertNothingSent();
    }

    public function test_it_does_not_retry_what_cannot_pass(): void
    {
        $media = $this->stored();

        Compressor::fake([new ValidationException('Validation failed', 422, 'validation_failed')]);
        $job = (new CompressMedia($media->getKey()))->withFakeQueueInteractions();
        $job->handle(app(CompressorManager::class), app(MediaLibrary::class));
        $job->assertFailed();

        // A conversion that is no longer registered on the model.
        $job = (new CompressMedia($media->getKey(), 'gone'))->withFakeQueueInteractions();
        $job->handle(app(CompressorManager::class), app(MediaLibrary::class));
        $job->assertFailed();
    }

    public function test_it_retries_a_server_error(): void
    {
        $media = $this->stored();
        Compressor::fake([new InternalServerException('Oops', 503, 'unavailable')]);

        $job = (new CompressMedia($media->getKey()))->withFakeQueueInteractions();

        try {
            $job->handle(app(CompressorManager::class), app(MediaLibrary::class));
            $this->fail('No exception was thrown.');
        } catch (InternalServerException) {
            $job->assertNotFailed();
        }
    }

    public function test_a_job_that_failed_for_good_dispatches_an_event(): void
    {
        Event::fake([MediaCompressionFailed::class]);
        $exception = new ValidationException('Validation failed', 422, 'validation_failed');

        (new CompressMedia(7, 'thumb'))->failed($exception);

        Event::assertDispatched(MediaCompressionFailed::class, fn (MediaCompressionFailed $event) => $event->mediaId === 7
            && $event->conversion === 'thumb'
            && $event->exception === $exception);
    }

    /**
     * A media item with its conversion, added without compressing anything.
     */
    public function test_restoring_the_original_gives_the_media_item_its_size_back(): void
    {
        (require __DIR__.'/../../database/migrations/2026_12_14_000000_create_compressor_files_table.php')->up();
        Storage::fake('local');

        $media = $this->stored();
        $path = $media->getPathRelativeToRoot();
        $before = Storage::disk('media')->get($path);
        Compressor::fake([['contents' => 'tiny']]);

        $this->handle(new CompressMedia($media->getKey()));

        $this->assertSame(4, $media->refresh()->size);
        $this->assertSame(strlen($before) - 4, Compressor::disk('media')->history($path)->saved);

        $this->assertTrue(Compressor::disk('media')->restore($path));

        $media->refresh();

        $this->assertSame($before, Storage::disk('media')->get($path));
        $this->assertSame(strlen($before), $media->size);
        $this->assertFalse($media->hasCustomProperty('compressor.original'));
    }

    protected function stored(): Media
    {
        return $this->quiet(fn () => $this->add()->refresh());
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    protected function quiet(\Closure $callback): mixed
    {
        MediaLibrary::compressWhen(fn () => false);

        try {
            return $callback();
        } finally {
            MediaLibrary::compressWhen(null);
        }
    }

    protected function handle(CompressMedia $job): void
    {
        $job->handle(app(CompressorManager::class), app(MediaLibrary::class));
    }
}
