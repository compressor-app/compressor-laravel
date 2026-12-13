<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests\MediaLibrary;

use Compressor\Laravel\Facades\Compressor;
use Compressor\Laravel\MediaLibrary\Events\MediaCompressed;
use Compressor\Laravel\MediaLibrary\Jobs\CompressMedia;
use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Compressor\Laravel\Tests\MediaLibrary\Models\Post;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class CompressAddedMediaTest extends MediaLibraryTestCase
{
    public function test_an_added_file_and_its_conversion_are_compressed_where_they_are(): void
    {
        $original = $this->jpeg(95);
        $smaller = $this->jpeg(40);
        Event::fake([MediaCompressed::class]);
        Compressor::fake([['contents' => $smaller], ['contents' => 'a smaller thumb']]);

        // The sync queue runs every job at once.
        $media = $this->add(contents: $original)->refresh();

        $this->assertSame($smaller, Storage::disk('media')->get($media->getPathRelativeToRoot()));
        $this->assertSame('a smaller thumb', Storage::disk('media')->get($media->getPathRelativeToRoot('thumb')));

        $this->assertSame('photo.jpg', $media->file_name);
        $this->assertSame(strlen($smaller), $media->size);
        $this->assertSame(strlen($original) - strlen($smaller), $media->getCustomProperty('compressor.original'));
        $this->assertGreaterThan(0, $media->getCustomProperty('compressor.conversions.thumb'));
        $this->assertTrue($media->hasGeneratedConversion('thumb'));

        Compressor::assertUploaded('photo.jpg', 1);
        Compressor::assertUploaded('photo-thumb.jpg', 1);

        Event::assertDispatched(MediaCompressed::class, fn (MediaCompressed $event) => $event->media->is($media)
            && $event->conversion === null
            && $event->file->written
            && $event->media->size === strlen($smaller));
        Event::assertDispatched(MediaCompressed::class, fn (MediaCompressed $event) => $event->conversion === 'thumb');
    }

    public function test_it_queues_one_job_for_the_original_and_one_for_each_conversion(): void
    {
        config(['compressor.queue.connection' => 'redis', 'compressor.queue.name' => 'media']);
        Queue::fake([CompressMedia::class]);
        $this->travelTo(now());

        $media = $this->add();

        Queue::assertPushed(CompressMedia::class, 2);
        Queue::assertPushed(CompressMedia::class, fn (CompressMedia $job) => $job->mediaId === $media->getKey()
            && $job->conversion === null
            && $job->waitUntil === time() + 120
            && $job->connection === 'redis'
            && $job->queue === 'media');
        Queue::assertPushed(CompressMedia::class, fn (CompressMedia $job) => $job->conversion === 'thumb' && $job->waitUntil === null);
    }

    public function test_it_does_nothing_unless_it_is_turned_on(): void
    {
        $this->assertFalse((require __DIR__.'/../../config/compressor.php')['media_library']['enabled']);

        config(['compressor.media_library.enabled' => false]);
        Queue::fake([CompressMedia::class]);

        $this->add();

        Queue::assertNothingPushed();
    }

    public function test_originals_and_conversions_can_be_left_out(): void
    {
        Queue::fake([CompressMedia::class]);

        config(['compressor.media_library.originals' => false]);
        $this->add();

        Queue::assertPushed(CompressMedia::class, 1);
        Queue::assertPushed(CompressMedia::class, fn (CompressMedia $job) => $job->conversion === 'thumb');

        config(['compressor.media_library.originals' => true, 'compressor.media_library.conversions' => false]);
        $this->add();

        Queue::assertPushed(CompressMedia::class, 2);
        Queue::assertPushed(CompressMedia::class, fn (CompressMedia $job) => $job->conversion === null);
    }

    public function test_collections_can_be_chosen(): void
    {
        Queue::fake([CompressMedia::class]);

        config(['compressor.media_library.collections' => ['photos']]);
        $this->add('documents', 'a.pdf', '%PDF-1.4');
        Queue::assertNothingPushed();

        config(['compressor.media_library.collections' => [], 'compressor.media_library.except_collections' => ['documents']]);
        $this->add('documents', 'a.pdf', '%PDF-1.4');
        Queue::assertNothingPushed();

        config(['compressor.media_library.except_collections' => []]);
        $this->add('documents', 'a.pdf', '%PDF-1.4');
        Queue::assertPushed(CompressMedia::class, 1);
    }

    public function test_a_closure_decides_per_file(): void
    {
        Queue::fake([CompressMedia::class]);
        MediaLibrary::compressWhen(fn (Media $media, ?string $conversion) => $media->model instanceof Post && $conversion !== null);

        $this->add();

        Queue::assertPushed(CompressMedia::class, 1);
        Queue::assertPushed(CompressMedia::class, fn (CompressMedia $job) => $job->conversion === 'thumb');
    }
}
