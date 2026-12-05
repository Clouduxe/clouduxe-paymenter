<?php

declare(strict_types=1);

namespace Clouduxe\Internal;

use Clouduxe\Clouduxe;
use Clouduxe\ClouduxeObject;
use Clouduxe\Exception\ApiError;
use Clouduxe\Exception\ClouduxeException;
use Clouduxe\Exception\ConnectionError;
use Clouduxe\Generated\Meta;
use Clouduxe\HttpRequest;
use Clouduxe\Page;
use Clouduxe\Transport;
use Clouduxe\TransportFailure;

/**
 * The request loop (spec 12, 6.2 and 6.5): the headers, the automatic Idempotency-Key (made once per call, before the
 * first attempt, and reused unchanged on every retry), the retries with exponential backoff, jitter and Retry-After,
 * each attempt's timeout, and the mapping of an error answer to its class. Retries go only to a call that is safe to
 * repeat: a GET, a write the contract keys, or orders.preview, which writes nothing (Meta's retrySafe).
 *
 * @internal
 */
final class Requester
{
    /** The edge and server statuses a call is retried on (spec 12). */
    public const RETRY_STATUSES = [429, 500, 502, 503, 504, 520, 522, 524];

    /** The backoff: 0.5 s doubling to 8 s, half fixed and half random, so a delay is never 0. */
    public const BACKOFF_BASE = 0.5;
    public const BACKOFF_CAP = 8.0;

    public function __construct(
        private readonly ApiKey $key,
        private readonly string $version,
        private readonly string $baseUrl,
        private readonly bool $allowHttp,
        private readonly float $timeout,
        private readonly int $maxRetries,
        private readonly float $maxRetryAfter,
        private readonly Transport $transport,
        private readonly Clock $clock,
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'version' => $this->version, 'apiKey' => '[redacted]'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A client carrying an API key is never serialized.');
    }

    /**
     * Sends one operation, with its retries, and answers its model (or, for a list, its first Page).
     *
     * @param array<array-key, mixed>|\stdClass|null $params the query or the body, as the operation takes
     * @param array<array-key, mixed> $options per-call options: idempotencyKey (a keyed write only), timeout, maxRetries
     */
    public function call(string $sdkMethod, string $path, array|\stdClass|null $params, array $options): mixed
    {
        $op = Meta::OPERATIONS[$sdkMethod] ?? null;
        if ($op === null) {
            throw new \LogicException('No operation ' . $sdkMethod . ' in this release.');
        }
        Options::only($options, $op['keyed'] ? ['idempotencyKey', 'timeout', 'maxRetries'] : ['timeout', 'maxRetries'], $sdkMethod);
        $timeout = Options::seconds('timeout', $options['timeout'] ?? null, $this->timeout);
        $maxRetries = Options::count('maxRetries', $options['maxRetries'] ?? null, $this->maxRetries);
        $key = null;
        if ($op['keyed']) {
            $key = $options['idempotencyKey'] ?? self::uuid();
            if (!Options::headerSafe($key)) {
                throw new \InvalidArgumentException('idempotencyKey must be printable ASCII with no spaces (1 to 128 of A-Z a-z 0-9 _ . : - is what the API takes).');
            }
        }
        self::checkPath($path, $op['path']);
        $body = $op['params'] === 'body' ? self::encodeBody($params ?? [], Meta::BODY_SHAPES[$sdkMethod]) : null;
        // Built once, before any attempt, from checked values; each attempt gets its own copy (arrays are values).
        $headers = ['Clouduxe-Version: ' . $this->version, 'User-Agent: clouduxe-php/' . Clouduxe::VERSION, 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($key !== null) {
            $headers[] = 'Idempotency-Key: ' . $key;
        }
        $url = $this->baseUrl . $path;
        $query = [];
        if ($op['params'] === 'query') {
            $query = $params instanceof \stdClass ? get_object_vars($params) : ($params ?? []);
        }
        if (!$op['list']) {
            return $this->send($op, $url . self::queryString($query), $headers, $body, $key, $timeout, $maxRetries);
        }
        $fetch = null;
        $fetch = function (string $cursor) use (&$fetch, $op, $url, $query, $headers, $key, $timeout, $maxRetries): Page {
            $response = $this->send($op, $url . self::queryString(['cursor' => $cursor] + $query), $headers, null, $key, $timeout, $maxRetries);
            return new Page($response, $fetch, $op['paged'], $cursor);
        };
        $start = isset($query['cursor']) && is_string($query['cursor']) ? $query['cursor'] : null;
        return new Page($this->send($op, $url . self::queryString($query), $headers, null, $key, $timeout, $maxRetries), $fetch, $op['paged'], $start);
    }

    /**
     * @param array<string, mixed> $op
     * @param list<string> $headers
     */
    private function send(array $op, string $url, array $headers, ?string $body, ?string $key, float $timeout, int $maxRetries): ClouduxeObject
    {
        for ($attempt = 0; ; $attempt++) {
            $outcome = $this->attempt($op, $url, $headers, $body, $key, $timeout);
            if ($outcome instanceof ClouduxeObject) {
                return $outcome;
            }
            [$error, $retryable] = $outcome;
            if (!$retryable || $attempt >= $maxRetries) {
                throw $error;
            }
            if ($error->retryAfter !== null && $error->retryAfter > $this->maxRetryAfter) {
                throw $error;
            }
            $this->clock->sleep(self::retryDelay($attempt, $error->retryAfter, $this->clock->random()));
        }
    }

    /**
     * One attempt: the answer's model, or the error and whether it may be retried.
     *
     * @param array<string, mixed> $op
     * @param list<string> $headers
     * @return ClouduxeObject|array{0: ClouduxeException, 1: bool}
     */
    private function attempt(array $op, string $url, array $headers, ?string $body, ?string $key, float $timeout): ClouduxeObject|array
    {
        try {
            $res = $this->transport->send(new HttpRequest($op['method'], $url, $this->key, $headers, $body, $timeout, $this->allowHttp));
        } catch (TransportFailure $f) {
            $message = $f->timedOut ? 'The request timed out after ' . $timeout . ' s.' : 'The request got no answer (a network error).';
            // getSecret's reads are counted: after a lost answer the read may have counted, so it is never retried.
            return [new ConnectionError($message, ['idempotencyKey' => $key], $f, $f->timedOut), $op['retrySafe'] && $op['retry'] === 'standard'];
        }
        $requestId = $res->header('x-request-id');
        if ($res->status >= 200 && $res->status < 300) {
            try {
                $data = json_decode($res->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException $e) {
                throw new ApiError('The API answered ' . $res->status . ' with a body that is not JSON.', ['status' => $res->status, 'requestId' => $requestId, 'idempotencyKey' => $key], $e);
            }
            if (!$data instanceof \stdClass) {
                throw new ApiError('The API answered ' . $res->status . ' with JSON that is not an object.', ['status' => $res->status, 'requestId' => $requestId, 'idempotencyKey' => $key]);
            }
            return $op['response']::constructFrom($data);
        }
        if ($res->status >= 300 && $res->status < 400) {
            return [new ApiError('The API answered a redirect (HTTP ' . $res->status . '); redirects are never followed.', ['status' => $res->status, 'requestId' => $requestId, 'idempotencyKey' => $key]), false];
        }
        $env = self::envelope($res->body);
        $class = $env !== null && $env['type'] !== null && isset(Meta::ERROR_CLASSES[$env['type']]) ? Meta::ERROR_CLASSES[$env['type']] : ApiError::class;
        $error = new $class($env['message'] ?? ('The API answered HTTP ' . $res->status . '.'), [
            'type' => $env['type'] ?? null, 'errorCode' => $env['code'] ?? null, 'param' => $env['param'] ?? null,
            'requestId' => $env['requestId'] ?? $requestId, 'status' => $res->status, 'docUrl' => $env['docUrl'] ?? null,
            'idempotencyKey' => $key, 'retryAfter' => self::parseRetryAfter($res->header('retry-after'), $this->clock->now()),
        ]);
        return [$error, $op['retrySafe'] && self::retryableAnswer($op['retry'], $res->status, $error->errorCode)];
    }

    /** Whether an answer's status and code are retried, for an operation's retry set. */
    public static function retryableAnswer(string $retry, int $status, ?string $code): bool
    {
        if ($retry === 'secret') {
            return $status === 429 || ($status === 503 && $code !== 'outcome_unknown');
        }
        return in_array($status, self::RETRY_STATUSES, true) || ($status === 409 && $code === 'idempotency_in_progress');
    }

    /** The wait before retry number attempt + 1, in seconds: the jittered backoff, or Retry-After when that is longer. */
    public static function retryDelay(int $attempt, ?float $retryAfter, float $random): float
    {
        $backoff = min(self::BACKOFF_CAP, self::BACKOFF_BASE * (2 ** $attempt));
        $jittered = $backoff / 2 + $random * ($backoff / 2);
        return $retryAfter === null ? $jittered : max($retryAfter, $jittered);
    }

    /** Retry-After in seconds: delta seconds, or an HTTP date; null when absent or unreadable. */
    public static function parseRetryAfter(?string $value, float $now): ?float
    {
        if ($value === null) {
            return null;
        }
        $v = trim($value);
        if (preg_match('/\A\d+\z/', $v) === 1) {
            return (float) $v;
        }
        $at = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $v, new \DateTimeZone('UTC'));
        if ($at === false) {
            return null;
        }
        return max(0.0, $at->getTimestamp() - $now);
    }

    /**
     * The API's error envelope from a body, or null when the body is not one (an edge page, an empty body).
     *
     * @return array{type: ?string, code: ?string, message: ?string, param: ?string, requestId: ?string, docUrl: ?string}|null
     */
    public static function envelope(string $body): ?array
    {
        $parsed = json_decode($body, true);
        if (!is_array($parsed) || !isset($parsed['error']) || !is_array($parsed['error'])) {
            return null;
        }
        $e = $parsed['error'];
        $text = static fn (string $k): ?string => isset($e[$k]) && is_string($e[$k]) ? $e[$k] : null;
        return ['type' => $text('type'), 'code' => $text('code'), 'message' => $text('message'), 'param' => $text('param'), 'requestId' => $text('requestId'), 'docUrl' => $text('docUrl')];
    }

    /**
     * The query string: a boolean goes out as true or false (never PHP's 1 and empty), null is left out, and a value
     * that is not a string, number or boolean is refused.
     *
     * @param array<array-key, mixed> $query
     */
    public static function queryString(array $query): string
    {
        $parts = [];
        foreach ($query as $k => $v) {
            if ($v === null) {
                continue;
            }
            if (is_bool($v)) {
                $s = $v ? 'true' : 'false';
            } elseif (is_int($v) || is_string($v)) {
                $s = (string) $v;
            } elseif (is_float($v) && is_finite($v)) {
                $s = (string) $v;
            } else {
                throw new \InvalidArgumentException('The query parameter ' . $k . ' must be a string, a finite number or a boolean.');
            }
            $parts[] = rawurlencode((string) $k) . '=' . rawurlencode($s);
        }
        return $parts === [] ? '' : '?' . implode('&', $parts);
    }

    /**
     * Defence in depth behind PathParam: the path must have the operation's template's segments, its fixed ones as they
     * are and no parameter empty, "." or "..".
     */
    public static function checkPath(string $path, string $template): void
    {
        $got = explode('/', $path);
        $want = explode('/', $template);
        $ok = count($got) === count($want);
        foreach ($want as $i => $w) {
            if (!$ok) {
                break;
            }
            $g = $got[$i];
            if (str_starts_with($w, '{')) {
                $ok = $g !== '' && $g !== '.' && $g !== '..';
            } else {
                $ok = $g === $w;
            }
        }
        if (!$ok) {
            throw new \InvalidArgumentException('The path for ' . $template . ' is not that operation\'s path; refused.');
        }
    }

    /**
     * The request body as JSON. Where the contract has an object, an empty PHP array goes out as {} (json_encode alone
     * would send []): an empty body, an empty metadata map.
     *
     * @param array<array-key, mixed>|\stdClass $params
     * @param array<int, mixed> $shape
     */
    public static function encodeBody(array|\stdClass $params, array $shape): string
    {
        try {
            return json_encode(self::shapeBody($params, $shape), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('The request body cannot be sent as JSON: ' . $e->getMessage() . '.', 0, $e);
        }
    }

    /** @param array<int, mixed> $shape */
    private static function shapeBody(mixed $v, array $shape): mixed
    {
        switch ($shape[0]) {
            case 'object':
            case 'map':
                if (is_array($v) || $v instanceof \stdClass) {
                    $out = new \stdClass();
                    foreach (is_array($v) ? $v : get_object_vars($v) as $k => $x) {
                        $sub = $shape[0] === 'map' ? $shape[1] : ($shape[1][$k] ?? $shape[2]);
                        $out->{(string) $k} = $sub === null ? $x : self::shapeBody($x, $sub);
                    }
                    return $out;
                }
                return $v;
            case 'list':
                return is_array($v) && array_is_list($v) ? array_map(static fn (mixed $x): mixed => self::shapeBody($x, $shape[1]), $v) : $v;
            default:
                return $v;
        }
    }

    /** A version 4 UUID from the system's secure random source. */
    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }
}
