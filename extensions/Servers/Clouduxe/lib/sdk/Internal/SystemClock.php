<?php

declare(strict_types=1);

namespace Clouduxe\Internal;

/** @internal */
final class SystemClock implements Clock
{
    public function now(): float
    {
        return microtime(true);
    }

    public function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        $whole = (int) floor($seconds);
        if ($whole > 0) {
            sleep($whole);
        }
        $micro = (int) round(($seconds - $whole) * 1000000);
        if ($micro > 0) {
            usleep($micro);
        }
    }

    public function random(): float
    {
        return random_int(0, 1000000) / 1000000;
    }
}
