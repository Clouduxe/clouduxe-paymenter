<?php

declare(strict_types=1);

namespace Clouduxe;

use Clouduxe\Internal\ApiKey;

/**
 * One attempt's request, as the SDK hands it to a Transport. The API key is held apart from the other headers and joins
 * them only in headerLines(), so it never travels as a plain string argument (it would show in a stack trace).
 */
final class HttpRequest
{
    /**
     * @internal
     * @param list<string> $headers each "Name: value", without Authorization
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        private readonly ApiKey $key,
        private readonly array $headers,
        public readonly ?string $body,
        public readonly float $timeout,
        public readonly bool $allowHttp,
    ) {
    }

    /** @return list<string> every header line to send, Authorization first */
    public function headerLines(): array
    {
        return [$this->key->authorization(), ...$this->headers];
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['method' => $this->method, 'url' => $this->url, 'headers' => ['Authorization: [redacted]', ...$this->headers], 'timeout' => $this->timeout];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A request carrying an API key is never serialized.');
    }
}
