<?php

declare(strict_types=1);

namespace Clouduxe;

/** No HTTP answer arrived. The SDK retries it where the call allows, then throws ConnectionError. */
class TransportFailure extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $timedOut = false, int $errno = 0)
    {
        parent::__construct($message, $errno);
    }
}
