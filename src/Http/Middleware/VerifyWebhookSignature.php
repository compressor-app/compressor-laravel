<?php

declare(strict_types=1);

namespace Compressor\Laravel\Http\Middleware;

use Closure;
use Compressor\Exception\WebhookVerificationException;
use Compressor\Laravel\Compressor;
use Compressor\Webhook;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Lets a webhook delivery through only when its signature is valid. The job
 * of the delivery is then in the request attribute "compressor.job".
 */
class VerifyWebhookSignature
{
    public function __construct(protected Compressor $compressor) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $job = $this->compressor->verifyWebhook(
                $request->getContent(),
                (string) $request->header(Webhook::SIGNATURE_HEADER, ''),
            );
        } catch (WebhookVerificationException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        }

        $request->attributes->set('compressor.job', $job);

        return $next($request);
    }
}
