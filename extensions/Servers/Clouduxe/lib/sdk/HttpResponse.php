<?php

declare(strict_types=1);

namespace Clouduxe;

/** One HTTP answer: its status, its headers by lower-case name, and its body. */
final class HttpResponse
{
    /**
     * @param array<string, string> $headers by lower-case name
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
