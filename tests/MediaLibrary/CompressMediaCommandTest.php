<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests\MediaLibrary;

use Compressor\Laravel\MediaLibrary\Jobs\CompressMedia;
use Compressor\Laravel\MediaLibrary\MediaLibrary;
use Compressor\Laravel\Tests\MediaLibrary\Models\Post;
use Illuminate\Support\Facades\Queue;

class CompressMediaCommandTest extends MediaLibraryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([CompressMedia::class]);
        MediaLibrary::compressWhen(fn () => false);

        $this->add();
        $this->add('documents', 'a.pdf', '%PDF-1.4');

        MediaLibrary::compressWhen(null);
    }

    public function test_it_queues_the_files_that_are_already_there(): void
    {
        $this->artisan('compressor:media-library')
            ->expectsOutputToContain('Queued 2 originals and 1 conversion.')
            ->assertSuccessful();

        Queue::assertPushed(CompressMedia::class, 3);
        Queue::assertPushed(CompressMedia::class, fn (CompressMedia $job) => $job->conversion === 'thumb');
        Queue::assertNotPushed(CompressMedia::class, fn (CompressMedia $job) => $job->waitUntil !== null);
    }

    public function test_it_skips_what_was_compressed_before_unless_forced(): void
    {
        $media = Post::first()->getFirstMedia('photos');
        $media->setCustomProperty('compressor.original', 0)->setCustomProperty('compressor.conversions.thumb', 120)->save();

        $this->artisan('compressor:media-library')
            ->expectsOutputToContain('Queued 1 original and 0 conversions.')
            ->assertSuccessful();

        $this->artisan('compressor:media-library --force')
            ->expectsOutputToContain('Queued 2 originals and 1 conversion.')
            ->assertSuccessful();
    }

    public function test_it_can_be_limited_to_collections_and_models(): void
    {
        $this->artisan('compressor:media-library --collection=documents')
            ->expectsOutputToContain('Queued 1 original and 0 conversions.')
            ->assertSuccessful();

        $this->artisan('compressor:media-library', ['--model' => Post::class, '--collection' => ['photos']])
            ->expectsOutputToContain('Queued 1 original and 1 conversion.')
            ->assertSuccessful();

        $this->artisan('compressor:media-library --model=App\\\\Models\\\\Other')
            ->expectsOutputToContain('Queued 0 originals and 0 conversions.')
            ->assertSuccessful();
    }

    public function test_a_dry_run_queues_nothing(): void
    {
        $this->artisan('compressor:media-library --dry-run')
            ->expectsOutputToContain('Would queue 2 originals and 1 conversion.')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    public function test_it_follows_the_settings(): void
    {
        config(['compressor.media_library.conversions' => false, 'compressor.media_library.except_collections' => ['documents']]);

        $this->artisan('compressor:media-library')
            ->expectsOutputToContain('Queued 1 original and 0 conversions.')
            ->assertSuccessful();
    }

    public function test_it_refuses_options_that_convert_to_another_format(): void
    {
        config(['compressor.media_library.options' => ['image' => ['output' => ['format' => 'webp']]]]);

        $this->artisan('compressor:media-library')->assertFailed();

        Queue::assertNothingPushed();
    }
}
