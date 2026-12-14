<?php

declare(strict_types=1);

namespace Compressor\Laravel\Facades;

use Compressor\Laravel\Testing\CompressorFake;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Compressor\Job upload(mixed $file, array<string, mixed> $options = [], array<string, mixed> $requestOptions = [])
 * @method static \Compressor\Job fetch(string $url, array<string, mixed> $options = [], array<string, mixed> $requestOptions = [])
 * @method static \Compressor\Service\JobsService jobs()
 * @method static \Compressor\Account account()
 * @method static \Compressor\Laravel\Disk disk(string|null $name = null)
 * @method static \Compressor\Laravel\History history()
 * @method static string webhookUrl()
 * @method static \Compressor\Job verifyWebhook(string $payload, string $signatureHeader)
 * @method static \Compressor\Client client()
 * @method static void assertUploaded(string|callable|null $filter = null, int|null $times = null)
 * @method static void assertNotUploaded(string|callable|null $filter = null)
 * @method static void assertFetched(string|callable|null $filter = null, int|null $times = null)
 * @method static void assertNotFetched(string|callable|null $filter = null)
 * @method static void assertCompressed(string $path, string|null $disk = null)
 * @method static void assertNotCompressed(string $path, string|null $disk = null)
 * @method static void assertSentCount(int $count)
 * @method static void assertNothingSent()
 *
 * @see \Compressor\Laravel\Compressor
 * @see CompressorFake
 */
class Compressor extends Facade
{
    /**
     * Replaces the API with a fake for the rest of the test: no request
     * leaves the application, and every upload and fetch is recorded.
     *
     * Each response answers one upload or fetch, in order: an array of job
     * fields to override, or an exception to throw. Calls beyond the list
     * get a completed job.
     *
     * @param  array<int, array<string, mixed>|\Throwable>  $responses
     */
    public static function fake(array $responses = []): CompressorFake
    {
        $fake = new CompressorFake(static::getFacadeApplication(), $responses);

        static::swap($fake);
        static::getFacadeApplication()->instance(\Compressor\Laravel\Compressor::class, $fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return \Compressor\Laravel\Compressor::class;
    }
}
