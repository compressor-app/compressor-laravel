<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests;

use Compressor\Client;
use Compressor\Exception\JobFailedException;
use Compressor\Exception\QuotaExceededException;
use Compressor\Exception\UnprocessableEntityException;
use Compressor\FileInput;
use Compressor\Job;
use Compressor\Laravel\Compressor as Manager;
use Compressor\Laravel\Facades\Compressor;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\AssertionFailedError;

class FakeTest extends TestCase
{
    public function test_fake_replaces_the_manager_everywhere(): void
    {
        $fake = Compressor::fake();

        $this->assertSame($fake, Compressor::getFacadeRoot());
        $this->assertSame($fake, $this->app->make(Manager::class));
        $this->assertSame($fake, $this->app->make('compressor'));
        $this->assertSame($fake->client(), $this->app->make(Client::class));
    }

    public function test_an_upload_returns_a_completed_job_that_can_be_downloaded(): void
    {
        Compressor::fake([['contents' => 'small']]);

        $job = Compressor::upload(FileInput::fromBytes('a larger file', 'photo.jpg'), ['image' => ['compression' => 'ultra']]);

        $this->assertSame(Job::STATUS_COMPLETED, $job->status);
        $this->assertSame('photo.jpg', $job->input['name']);
        $this->assertSame('image', $job->input['type']);
        $this->assertSame('jpeg', $job->input['format']);
        $this->assertSame(13, $job->input['size']);
        $this->assertSame(5, $job->output['size']);
        $this->assertSame(8, $job->savedBytes);
        $this->assertSame('small', $job->contents());

        $path = tempnam(sys_get_temp_dir(), 'test');
        $job->download($path);
        $this->assertSame('small', file_get_contents($path));
        unlink($path);

        Compressor::assertUploaded('photo.jpg');
        Compressor::assertUploaded(fn (string $filename, array $options, string $contents) => $options['image']['compression'] === 'ultra' && $contents === 'a larger file');
        Compressor::assertUploaded(times: 1);
        Compressor::assertNotUploaded('other.jpg');
        Compressor::assertNotFetched();
        Compressor::assertSentCount(1);
    }

    public function test_an_uploaded_file_from_a_request_keeps_its_original_name(): void
    {
        Compressor::fake();

        $job = Compressor::upload(UploadedFile::fake()->createWithContent('Holiday Photo.PNG', 'png bytes'));

        $this->assertSame('Holiday Photo.PNG', $job->input['name']);
        $this->assertSame('png', $job->input['format']);

        Compressor::assertUploaded('Holiday Photo.PNG');
    }

    public function test_a_path_and_a_stream_can_be_uploaded(): void
    {
        Compressor::fake();

        $path = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($path, 'from disk');

        Compressor::upload($path, [], ['filename' => 'report.pdf']);
        Compressor::upload(new \SplFileInfo($path));
        Compressor::upload(fopen($path, 'rb'));

        unlink($path);

        Compressor::assertUploaded(fn (string $filename, array $options, string $contents) => $filename === 'report.pdf' && $contents === 'from disk');
        Compressor::assertUploaded(times: 3);
    }

    public function test_a_requested_format_shows_in_the_result(): void
    {
        Compressor::fake();

        $job = Compressor::upload(FileInput::fromBytes('x', 'photo.png'), ['image' => ['output' => ['format' => 'webp']]]);

        $this->assertSame('photo.webp', $job->output['name']);
        $this->assertSame('webp', $job->output['format']);
        $this->assertSame('image/webp', $job->output['mime']);
    }

    public function test_fetch_is_recorded(): void
    {
        Compressor::fake();

        $job = Compressor::fetch('https://example.com/files/video.mp4', ['video' => ['compression' => 'high']]);

        $this->assertSame('video.mp4', $job->input['name']);
        $this->assertSame('video', $job->input['type']);

        Compressor::assertFetched('https://example.com/files/video.mp4');
        Compressor::assertFetched(fn (string $url, array $options) => $options['video']['compression'] === 'high');
        Compressor::assertNotFetched('https://example.com/other.mp4');
        Compressor::assertNotUploaded();
    }

    public function test_async_returns_an_enqueued_job_that_can_be_waited_for(): void
    {
        Compressor::fake();

        $job = Compressor::fetch('https://example.com/a.png', ['async' => true]);

        $this->assertSame(Job::STATUS_ENQUEUED, $job->status);
        $this->assertNull($job->url);

        $this->assertSame(Job::STATUS_COMPLETED, Compressor::jobs()->get($job->id)->status);
        $this->assertSame($job->id, Compressor::jobs()->wait($job->id)->id);
    }

    public function test_webhook_true_stands_for_the_route_of_the_application(): void
    {
        Compressor::fake();

        $job = Compressor::fetch('https://example.com/a.png', ['webhook' => true]);

        $this->assertSame(Job::STATUS_ENQUEUED, $job->status);

        Compressor::assertFetched(fn (string $url, array $options) => $options['webhook'] === ['url' => 'http://localhost/compressor/webhook']);
    }

    public function test_responses_answer_calls_in_order(): void
    {
        Compressor::fake([
            ['id' => 'job_1'],
            new QuotaExceededException('Quota used up', 402, 'quota_exceeded'),
            ['status' => 'failed', 'error' => ['code' => 'corrupt_file', 'message' => 'The file is damaged.']],
        ]);

        $this->assertSame('job_1', Compressor::upload(FileInput::fromBytes('x', 'a.png'))->id);

        try {
            Compressor::upload(FileInput::fromBytes('x', 'b.png'));
            $this->fail('No exception was thrown.');
        } catch (QuotaExceededException $e) {
            $this->assertSame(402, $e->status);
        }

        try {
            Compressor::upload(FileInput::fromBytes('x', 'c.png'));
            $this->fail('No exception was thrown.');
        } catch (UnprocessableEntityException $e) {
            $this->assertSame('corrupt_file', $e->errorCode);
        }

        // Beyond the list: a completed job.
        $this->assertSame(Job::STATUS_COMPLETED, Compressor::upload(FileInput::fromBytes('x', 'd.png'))->status);

        Compressor::assertUploaded(times: 4);
    }

    public function test_a_failed_job_in_the_background_fails_the_wait(): void
    {
        Compressor::fake([['status' => 'failed']]);

        $job = Compressor::fetch('https://example.com/a.png', ['async' => true]);

        $this->assertSame(Job::STATUS_FAILED, Compressor::jobs()->get($job->id)->status);

        $this->expectException(JobFailedException::class);

        Compressor::jobs()->wait($job->id);
    }

    public function test_the_account_is_canned(): void
    {
        Compressor::fake();

        $this->assertSame('Fake key', Compressor::account()->key['name']);
    }

    public function test_assertions_fail_when_they_should(): void
    {
        Compressor::fake();

        Compressor::assertNothingSent();

        foreach ([
            fn () => Compressor::assertUploaded(),
            fn () => Compressor::assertFetched('https://example.com/a.png'),
            fn () => Compressor::assertSentCount(1),
            fn () => Compressor::assertCompressed('a.png'),
        ] as $assertion) {
            try {
                $assertion();
            } catch (AssertionFailedError) {
                continue;
            }

            $this->fail('An assertion passed that should have failed.');
        }
    }
}
