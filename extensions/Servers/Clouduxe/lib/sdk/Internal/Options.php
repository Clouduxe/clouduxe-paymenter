<?php

declare(strict_types=1);

namespace Clouduxe\Internal;

/**
 * Option checks. Every number must be finite (NaN would open a check: |x| > NaN is false), and no message ever
 * repeats a value, only an option's name.
 *
 * @internal
 */
final class Options
{
    /** What an HTTP header value may hold here: printable ASCII, no space. */
    public const HEADER_SAFE = '/\A[\x21-\x7e]+\z/';

    public static function headerSafe(#[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match(self::HEADER_SAFE, $value) === 1;
    }

    /**
     * Refuses a key the caller may not pass. The key is named only when it is a plain word, never a value.
     *
     * @param array<array-key, mixed> $options
     * @param list<string> $allowed
     */
    public static function only(#[\SensitiveParameter] array $options, array $allowed, string $where): void
    {
        foreach (array_keys($options) as $k) {
            if (!in_array($k, $allowed, true)) {
                $named = is_string($k) && preg_match('/\A[A-Za-z]{1,40}\z/', $k) === 1 ? ' ' . $k : '';
                throw new \InvalidArgumentException($where . ' takes no option' . $named . ' (it takes ' . implode(', ', $allowed) . ').');
            }
        }
    }

    /** A number of seconds: the fallback when null, else finite and positive (or 0 when allowZero). */
    public static function seconds(string $name, mixed $value, float $fallback, bool $allowZero = false): float
    {
        if ($value === null) {
            return $fallback;
        }
        if (!is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException($name . ' must be a number of seconds.');
        }
        $f = (float) $value;
        if (!is_finite($f) || $f < 0 || (!$allowZero && $f === 0.0)) {
            throw new \InvalidArgumentException($name . ' must be a finite number of seconds, ' . ($allowZero ? '0 or more.' : 'more than 0.'));
        }
        return $f;
    }

    /** A count: the fallback when null, else an integer, 0 or more. */
    public static function count(string $name, mixed $value, int $fallback): int
    {
        if ($value === null) {
            return $fallback;
        }
        if (!is_int($value) || $value < 0) {
            throw new \InvalidArgumentException($name . ' must be a whole number, 0 or more.');
        }
        return $value;
    }
}
