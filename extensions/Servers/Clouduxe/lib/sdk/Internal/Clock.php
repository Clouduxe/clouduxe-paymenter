<?php

declare(strict_types=1);

namespace Clouduxe\Internal;

/**
 * The time, the waits and the backoff's randomness, behind one seam so the SDK's tests never really sleep.
 *
 * @internal
 */
interface Clock
{
    /** Now, in unix seconds. */
    public function now(): float;

    public function sleep(float $seconds): void;

    /** A number from 0 to 1, for the backoff's jitter. */
    public function random(): float;
}
