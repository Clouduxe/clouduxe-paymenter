<?php

declare(strict_types=1);

namespace Clouduxe\Exception;

/** The API's idempotency_error (an Idempotency-Key was reused with a different request, or its first request is still running). */
class IdempotencyError extends ClouduxeException
{
}
