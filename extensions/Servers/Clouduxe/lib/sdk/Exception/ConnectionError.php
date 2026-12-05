<?php

declare(strict_types=1);

namespace Clouduxe\Exception;

/** No answer arrived: a network error or a timeout, after the retries the call allows. $status is null. */
class ConnectionError extends ClouduxeException
{
    /**
     * @param array{idempotencyKey?: ?string} $fields
     */
    public function __construct(string $message, array $fields = [], ?\Throwable $previous = null, public readonly bool $timedOut = false)
    {
        parent::__construct($message, $fields, $previous);
    }
}
