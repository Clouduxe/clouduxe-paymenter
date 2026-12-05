<?php

declare(strict_types=1);

namespace Clouduxe\Exception;

use Clouduxe\Model\Action;

/** waitForAction ran out of time before the action reached a final status. $action is the last one read. */
class WaitTimeoutError extends ClouduxeException
{
    public function __construct(string $message, public readonly ?Action $action = null)
    {
        parent::__construct($message);
    }
}
