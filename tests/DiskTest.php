<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests;

use Compressor\Exception\InternalServerException;
use Compressor\Exception\UnprocessableEntityException;
use Compressor\Exception\ValidationException;
use Compressor\Laravel\Events\FileCompressed;
use Compressor\Laravel\Events\FileCompressionFailed;
use Compressor\Laravel\Facades\Compressor;
use Compressor\Laravel\Jobs\CompressFile;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

class DiskTest extends TestCase
{
    public function test_it_replaces_a_file_with_the_smaller_result(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('photos/1.jpg', 'the original bytes', 'public');
        Event::fake([FileCompressed::class]);
        Compressor::fake([['contents' => 'smaller']]);

        $file = Compressor::disk('s3')->compress('photos/1.jpg', ['image' => ['compression' => 'ultra']]);

        $this->assertSame('smaller', Storage::disk('s3')->get('photos/1.jpg'));
        $this->assertSame('public', Storage::disk('s3')->getVisibility('photos/1.jpg'));

        $this->assertSame('s3', $file->disk);
        $this->assertSame('photos/1.jpg', $file->path);
        $this->assertTrue($file->written);
        $this->assertTrue($file->replacedOriginal());
        $this->assertSame(11, $file->savedBytes());
        $this->assertSame(61.1, $file->savedPercent());
        $this->assertStringEndsWith('photos/1.jpg', $file->url());

        Compressor::assertUploaded(fn (string $filename, array $options, string $contents) => $filename === '1.jpg' && $contents === 'the original bytes' && $options['image']['compression'] === 'ultra');
        Compressor::assertCompressed('photos/1.jpg', 's3');
        Compressor::assertNotCompressed('photos/1.jpg', 'local');

        Event::assertDispatched(FileCompressed::class, fn (FileCompressed $event) => $event->file === $file);
    }

    public function test_a_result_that_is_not_smaller_is_not_written(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('a.png', 'tiny');
        Compressor::fake([['contents' => 'this result is larger']]);

        $file = Compressor::disk('local')->compress('a.png');

        $this->assertFalse($file->written);
        $this->assertFalse($file->replacedOriginal());
        $this->assertSame(0, $file->savedBytes());
        $this->assertSame('tiny', Storage::disk('local')->get('a.png'));
    }

    public function test_a_converted_file_is_written_next_to_the_original(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('photos/cat.final.png', 'png bytes');
        Compressor::fake([['contents' => 'webp bytes that are longer']]);

        $file = Compressor::disk('local')->compress('photos/cat.final.png', ['image' => ['output' => ['format' => 'webp']]]);

        $this->assertSame('photos/cat.final.webp', $file->path);
        $this->assertSame('photos/cat.final.png', $file->sourcePath);
        $this->assertTrue($file->written);
        $this->assertFalse($file->replacedOriginal());
        $this->assertSame('webp bytes that are longer', Storage::disk('local')->get('photos/cat.final.webp'));
        $this->assertSame('png bytes', Storage::disk('local')->get('photos/cat.final.png'));
    }

    public function test_the_result_can_go_to_another_path_and_disk(): void
    {
        Storage::fake('uploads');
        Storage::fake('s3');
        Storage::disk('uploads')->put('tmp/abc', 'the original bytes');
        Compressor::fake([['contents' => 'smaller']]);

        $file = Compressor::disk('uploads')->compress('tmp/abc', to: 'videos/1.mp4', toDisk: 's3');

        $this->assertSame(['s3', 'videos/1.mp4', 'uploads', 'tmp/abc'], [$file->disk, $file->path, $file->sourceDisk, $file->sourcePath]);
        $this->assertSame('smaller', Storage::disk('s3')->get('videos/1.mp4'));
        $this->assertSame('the original bytes', Storage::disk('uploads')->get('tmp/abc'));
    }

    public function test_the_default_disk_comes_from_the_config(): void
    {
        config(['filesystems.default' => 'local']);
        $this->assertSame('local', Compressor::disk()->name());

        config(['compressor.disk' => 's3']);
        $this->assertSame('s3', Compressor::disk()->name());
    }

    public function test_a_missing_file_is_reported(): void
    {
        Storage::fake('local');
        Compressor::fake();

        try {
            Compressor::disk('local')->compress('nope.png');
            $this->fail('No exception was thrown.');
        } catch (FileNotFoundException $e) {
            $this->assertStringContainsString('nope.png', $e->getMessage());
        }

        Compressor::assertNothingSent();
    }

    public function test_options_that_keep_the_result_elsewhere_are_refused(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('a.png', 'x');
        Compressor::fake();

        foreach ([['async' => true], ['webhook' => true], ['store' => ['id' => 'abcdefghij', 'bucket' => 'b']]] as $options) {
            try {
                Compressor::disk('local')->compress('a.png', $options);
                $this->fail('No exception was thrown.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(array_key_first($options), $e->getMessage());
            }
        }

        Compressor::assertNothingSent();
    }

    public function test_queue_pushes_a_job_to_the_configured_queue(): void
    {
        Queue::fake();
        config(['compressor.queue.connection' => 'redis', 'compressor.queue.name' => 'media']);

        Compressor::disk('s3')->queue('photos/1.jpg', ['image' => ['compression' => 'ultra']], to: 'photos/1.min.jpg');

        Queue::assertPushed(CompressFile::class, fn (CompressFile $job) => $job->disk === 's3'
            && $job->path === 'photos/1.jpg'
            && $job->options === ['image' => ['compression' => 'ultra']]
            && $job->to === 'photos/1.min.jpg'
            && $job->connection === 'redis'
            && $job->queue === 'media');
    }

    public function test_the_queued_job_compresses_the_file(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('photos/1.jpg', 'the original bytes');
        Event::fake([FileCompressed::class]);
        Compressor::fake([['contents' => 'smaller']]);

        // The sync queue runs the job at once.
        Compressor::disk('s3')->queue('photos/1.jpg');

        $this->assertSame('smaller', Storage::disk('s3')->get('photos/1.jpg'));

        Event::assertDispatched(FileCompressed::class, fn (FileCompressed $event) => $event->file->path === 'photos/1.jpg');
    }

    public function test_the_queued_job_does_not_retry_what_the_api_refused(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('photos/1.jpg', 'x');

        foreach ([
            new ValidationException('Validation failed', 422, 'validation_failed'),
            ['status' => 'failed'],
        ] as $response) {
            Compressor::fake([$response]);

            $job = (new CompressFile('s3', 'photos/1.jpg'))->withFakeQueueInteractions();
            $job->handle(app(\Compressor\Laravel\Compressor::class));

            $job->assertFailed();
        }

        // A missing file cannot succeed later either.
        $job = (new CompressFile('s3', 'gone.jpg'))->withFakeQueueInteractions();
        $job->handle(app(\Compressor\Laravel\Compressor::class));
        $job->assertFailed();
    }

    public function test_the_queued_job_retries_a_server_error(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('photos/1.jpg', 'x');
        Compressor::fake([new InternalServerException('Oops', 503, 'unavailable')]);

        $job = (new CompressFile('s3', 'photos/1.jpg'))->withFakeQueueInteractions();

        try {
            $job->handle(app(\Compressor\Laravel\Compressor::class));
            $this->fail('No exception was thrown.');
        } catch (InternalServerException) {
            $job->assertNotFailed();
        }
    }

    public function test_a_job_that_failed_for_good_dispatches_an_event(): void
    {
        Event::fake([FileCompressionFailed::class]);

        $exception = new UnprocessableEntityException('The file could not be processed.', 422, 'processing_failed');

        (new CompressFile('s3', 'photos/1.jpg'))->failed($exception);

        Event::assertDispatched(FileCompressionFailed::class, fn (FileCompressionFailed $event) => $event->disk === 's3'
            && $event->path === 'photos/1.jpg'
            && $event->exception === $exception);
    }
}
