<?php

declare(strict_types=1);

namespace Compressor\Laravel\Tests;

use Compressor\Laravel\Events\CompressionCompleted;
use Compressor\Laravel\Events\CompressionFailed;
use Compressor\Laravel\Events\WebhookReceived;
use Compressor\Laravel\Facades\Compressor;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

class WebhookTest extends TestCase
{
    private const COMPLETED = '{"id":"job_9","status":"completed","url":"https://files.example.com/out.webp","input":{"name":"a.png","type":"image","format":"png","mime":"image/png","size":200,"sha1":"aa"},"output":{"name":"a.webp","type":"image","format":"webp","mime":"image/webp","size":50,"sha1":"bb"}}';

    private const FAILED = '{"id":"job_10","status":"failed","error":{"code":"processing_failed","message":"The file could not be processed."}}';

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([WebhookReceived::class, CompressionCompleted::class, CompressionFailed::class]);
    }

    private function deliver(string $payload, ?string $signature = null, ?string $delivery = 'dlv_1'): TestResponse
    {
        $signature ??= sprintf('t=%d,v1=%s', time(), hash_hmac('sha256', time().'.'.$payload, self::SECRET));

        return $this->call('POST', '/compressor/webhook', server: array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_COMPRESSOR_SIGNATURE' => $signature,
            'HTTP_COMPRESSOR_DELIVERY' => $delivery,
        ], fn ($value) => $value !== null), content: $payload);
    }

    public function test_a_completed_job_becomes_events(): void
    {
        $this->deliver(self::COMPLETED)->assertNoContent();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event) => $event->job->id === 'job_9' && $event->delivery === 'dlv_1');
        Event::assertDispatched(CompressionCompleted::class, fn (CompressionCompleted $event) => $event->job->savedPercent === 75.0 && $event->job->output['format'] === 'webp');
        Event::assertNotDispatched(CompressionFailed::class);
    }

    public function test_a_failed_job_becomes_events(): void
    {
        $this->deliver(self::FAILED)->assertNoContent();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertDispatched(CompressionFailed::class, fn (CompressionFailed $event) => $event->job->error['code'] === 'processing_failed');
        Event::assertNotDispatched(CompressionCompleted::class);
    }

    public function test_a_wrong_signature_is_refused(): void
    {
        $this->deliver(self::COMPLETED, sprintf('t=%d,v1=%s', time(), hash_hmac('sha256', time().'.'.self::COMPLETED, 'another secret')))->assertForbidden();
        $this->deliver(self::COMPLETED.' ')->assertNoContent();
        $this->deliver(self::COMPLETED, 'nonsense')->assertForbidden();
        $this->deliver(self::COMPLETED, '')->assertForbidden();

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
    }

    public function test_an_old_delivery_is_refused(): void
    {
        $old = time() - 3600;

        $this->deliver(self::COMPLETED, sprintf('t=%d,v1=%s', $old, hash_hmac('sha256', $old.'.'.self::COMPLETED, self::SECRET)))->assertForbidden();

        config(['compressor.webhook.tolerance' => 7200]);

        $this->deliver(self::COMPLETED, sprintf('t=%d,v1=%s', $old, hash_hmac('sha256', $old.'.'.self::COMPLETED, self::SECRET)))->assertNoContent();
    }

    public function test_a_repeated_delivery_is_handled_once(): void
    {
        $this->deliver(self::COMPLETED)->assertNoContent();
        $this->deliver(self::COMPLETED)->assertNoContent();
        $this->deliver(self::COMPLETED, delivery: 'dlv_2')->assertNoContent();

        Event::assertDispatchedTimes(CompressionCompleted::class, 2);
    }

    public function test_deduplication_can_be_turned_off(): void
    {
        config(['compressor.webhook.deduplicate' => false]);

        $this->deliver(self::COMPLETED)->assertNoContent();
        $this->deliver(self::COMPLETED)->assertNoContent();

        Event::assertDispatchedTimes(CompressionCompleted::class, 2);
    }

    public function test_without_a_secret_nothing_is_accepted(): void
    {
        config(['compressor.webhook.secret' => null]);

        $this->deliver(self::COMPLETED)->assertStatus(500);

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_the_fake_signs_payloads_for_tests(): void
    {
        $fake = Compressor::fake();

        $this->deliver(self::COMPLETED, $fake->webhookSignature(self::COMPLETED))->assertNoContent();

        Event::assertDispatched(CompressionCompleted::class);
    }

    public function test_get_is_not_allowed(): void
    {
        $this->get('/compressor/webhook')->assertStatus(405);
    }
}
