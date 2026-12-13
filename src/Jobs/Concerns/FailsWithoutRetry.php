<?php

declare(strict_types=1);

namespace Compressor\Laravel\Jobs\Concerns;

use Compressor\Exception\ApiException;
use Compressor\Exception\JobFailedException;
use Illuminate\Contracts\Filesystem\FileNotFoundException;

/**
 * For queued jobs that compress a file: a failure that would be the same on
 * the next attempt fails the job at once, the others are tried again.
 */
trait FailsWithoutRetry
{
    /**
     * @param  \Closure(): void  $compress
     */
    protected function attempt(\Closure $compress): void
    {
        try {
            $compress();
        } catch (ApiException $e) {
            // A request the API refused will be refused again.
            if ($e->status < 500 && ! in_array($e->status, [408, 409, 429], true)) {
                $this->fail($e);

                return;
            }

            throw $e;
        } catch (JobFailedException|FileNotFoundException|\InvalidArgumentException $e) {
            $this->fail($e);
        }
    }
}
