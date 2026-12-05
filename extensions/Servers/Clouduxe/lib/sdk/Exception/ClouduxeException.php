<?php

declare(strict_types=1);

namespace Clouduxe\Exception;

/**
 * Every error the SDK throws for a call: one subclass per error type of the API (spec 12), chosen by the answer's
 * error.type, never by its HTTP status (idempotency_error spans 400, 409 and 422).
 *
 * The API's code is $errorCode: PHP's own getCode() is final and holds an int, so here it is the HTTP status (0 when
 * there was no answer). $idempotencyKey is the key a write was sent with: to resume a write whose outcome you did not
 * see, call it again with ['idempotencyKey' => $e->idempotencyKey] (spec 6.5). $retryAfter is in seconds.
 */
abstract class ClouduxeException extends \RuntimeException
{
    /** The error type the API answered (an unknown one is kept as it came), or null with no error envelope. */
    public readonly ?string $type;

    /** The API's error code, for example insufficient_credit, or null with no error envelope. */
    public readonly ?string $errorCode;

    /** The request field the error is about, or null. */
    public readonly ?string $param;

    /** The request's id (the envelope's, else the X-Request-Id header): quote it to support. */
    public readonly ?string $requestId;

    /** The HTTP status, or null when no answer arrived. */
    public readonly ?int $status;

    /** A link to the error's documentation, or null. */
    public readonly ?string $docUrl;

    /** The Idempotency-Key a write was sent with, or null for a call that takes none. */
    public readonly ?string $idempotencyKey;

    /** Retry-After in seconds, or null when the answer had none. */
    public readonly ?float $retryAfter;

    /**
     * @param array{type?: ?string, errorCode?: ?string, param?: ?string, requestId?: ?string, status?: ?int, docUrl?: ?string, idempotencyKey?: ?string, retryAfter?: int|float|null} $fields
     */
    public function __construct(string $message, array $fields = [], ?\Throwable $previous = null)
    {
        $status = $fields['status'] ?? null;
        parent::__construct($message, is_int($status) ? $status : 0, $previous);
        $this->type = self::text($fields['type'] ?? null);
        $this->errorCode = self::text($fields['errorCode'] ?? null);
        $this->param = self::text($fields['param'] ?? null);
        $this->requestId = self::text($fields['requestId'] ?? null);
        $this->status = is_int($status) ? $status : null;
        $this->docUrl = self::text($fields['docUrl'] ?? null);
        $this->idempotencyKey = self::text($fields['idempotencyKey'] ?? null);
        $retryAfter = $fields['retryAfter'] ?? null;
        $this->retryAfter = is_int($retryAfter) || is_float($retryAfter) ? (float) $retryAfter : null;
    }

    private static function text(mixed $v): ?string
    {
        return is_string($v) ? $v : null;
    }
}
