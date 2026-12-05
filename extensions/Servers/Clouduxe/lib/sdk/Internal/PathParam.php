<?php

declare(strict_types=1);

namespace Clouduxe\Internal;

/**
 * One path parameter, encoded. rawurlencode keeps "", "." and ".." as they are, and a server or proxy that normalises
 * the path would then walk out of the resource (/v1/services/../wallet is /v1/wallet), so those three are refused
 * before any request.
 *
 * @internal
 */
final class PathParam
{
    public static function encode(string $name, string $value): string
    {
        if ($value === '' || $value === '.' || $value === '..') {
            throw new \InvalidArgumentException($name . ' must be an id, not "' . $value . '".');
        }
        return rawurlencode($value);
    }
}
