<?php

declare(strict_types=1);

namespace Clouduxe\Internal;

/**
 * The API key, held where a dump cannot show it: var_dump and print_r show it redacted, serialize refuses it, and it
 * becomes a header line only inside the transport. (var_export and reflection can still read private state.)
 *
 * @internal
 */
final class ApiKey
{
    public function __construct(#[\SensitiveParameter] private readonly string $value)
    {
    }

    public function authorization(): string
    {
        return 'Authorization: Bearer ' . $this->value;
    }

    /** True for a cxk_test_ key (the sandbox). */
    public function isTest(): bool
    {
        return str_starts_with($this->value, 'cxk_test_');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('An API key is never serialized.');
    }
}
