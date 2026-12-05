<?php

declare(strict_types=1);

namespace Clouduxe\Exception;

/** The API's permission_error (the key lacks a scope, or the account may not do this). */
class PermissionError extends ClouduxeException
{
}
