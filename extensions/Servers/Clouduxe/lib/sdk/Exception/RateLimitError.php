<?php

declare(strict_types=1);

namespace Clouduxe\Exception;

/** The API's rate_limit_error (too many requests; retryAfter says when to try again). */
class RateLimitError extends ClouduxeException
{
}
