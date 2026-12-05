<?php

declare(strict_types=1);

namespace Clouduxe\Exception;

/** A webhook delivery did not verify: no raw body, no or a malformed Clouduxe-Signature, no match, or a stale timestamp. */
class SignatureVerificationError extends ClouduxeException
{
}
