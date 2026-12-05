<?php

declare(strict_types=1);

namespace Clouduxe;

/**
 * Sends one HTTP request. The default is CurlTransport; pass your own as ['transport' => ...] to use another HTTP stack.
 * A transport never follows a redirect, never weakens TLS checks, and holds each attempt to $request->timeout seconds.
 */
interface Transport
{
    /**
     * @throws TransportFailure when no answer arrives (a network error, a refused protocol, or the timeout)
     */
    public function send(HttpRequest $request): HttpResponse;
}
