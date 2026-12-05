<?php

declare(strict_types=1);

namespace Clouduxe;

use Clouduxe\Exception\SignatureVerificationError;
use Clouduxe\Internal\Options;

/**
 * Webhook verification (spec 8.6 and 12).
 *
 * Clouduxe-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<raw body>"> (two v1 values during a secret
 * rotation). The key is the endpoint's whole signing secret (cxwhsec_ and all) as its bytes. The HMAC runs over "<t>."
 * and then the body's bytes exactly as received: pass file_get_contents('php://input'), never a re-encoded body. Every
 * v1 is compared in constant time (hash_equals); a t more than the tolerance (300 s) from the clock, either way, is
 * refused.
 */
final class Webhooks
{
    /** The tolerance spec 8.6 sets for a delivery's timestamp, in seconds. */
    public const DEFAULT_TOLERANCE = 300;

    /**
     * Verifies a webhook delivery and answers its event, with data->object as its model.
     *
     * @param mixed $rawBody the request body exactly as received (a string)
     * @param mixed $signatureHeader the Clouduxe-Signature header: $_SERVER['HTTP_CLOUDUXE_SIGNATURE'] (a string; a list of strings is joined)
     * @param mixed $secret the endpoint's signing secret (cxwhsec_...)
     * @param array{tolerance?: int|float, now?: int|float} $options tolerance in seconds (default 300); now in unix seconds (default the clock)
     * @throws SignatureVerificationError when the body is not raw, the header is missing or malformed, no v1 matches, or
     *   t is outside the tolerance
     */
    public function verify(mixed $rawBody, mixed $signatureHeader, #[\SensitiveParameter] mixed $secret, array $options = []): Model\Event
    {
        Options::only($options, ['tolerance', 'now'], 'webhooks->verify');
        $tolerance = $options['tolerance'] ?? self::DEFAULT_TOLERANCE;
        $now = $options['now'] ?? time();
        // NaN would make every timestamp pass (|x| > NaN is false), so only finite values open the window.
        if (!(is_int($tolerance) || is_float($tolerance)) || !is_finite((float) $tolerance) || $tolerance < 0
            || !(is_int($now) || is_float($now)) || !is_finite((float) $now)) {
            throw new \InvalidArgumentException('tolerance must be a finite number of seconds, 0 or more, and now a finite unix time.');
        }
        if (!is_string($rawBody)) {
            throw new SignatureVerificationError('Pass the request\'s raw body (a string), exactly as received; a parsed or re-serialised body cannot be verified.');
        }
        $header = self::headerText($signatureHeader);
        if (!is_string($secret) || $secret === '') {
            throw new SignatureVerificationError('The signing secret is empty.');
        }
        $t = null;
        $v1 = [];
        foreach (explode(',', $header) as $part) {
            $i = strpos($part, '=');
            if ($i === false) {
                continue;
            }
            $k = trim(substr($part, 0, $i));
            $v = trim(substr($part, $i + 1));
            if ($k === 't') {
                if ($t !== null || preg_match('/\A\d{1,12}\z/', $v) !== 1) {
                    throw new SignatureVerificationError('The Clouduxe-Signature header has a bad timestamp.');
                }
                $t = $v;
            } elseif ($k === 'v1' && preg_match('/\A[0-9a-fA-F]{64}\z/', $v) === 1) {
                $v1[] = (string) hex2bin($v);
            }
        }
        if ($t === null) {
            throw new SignatureVerificationError('The Clouduxe-Signature header has no timestamp.');
        }
        if ($v1 === []) {
            throw new SignatureVerificationError('The Clouduxe-Signature header has no v1 signature.');
        }
        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret, true);
        $match = false;
        foreach ($v1 as $sig) {
            if (hash_equals($expected, $sig)) {
                $match = true;
            }
        }
        if (!$match) {
            throw new SignatureVerificationError('No signature matches the body and secret.');
        }
        if (abs($now - (int) $t) > $tolerance) {
            throw new SignatureVerificationError('The delivery\'s timestamp is more than ' . $tolerance . ' s from the clock.');
        }
        try {
            // Verified bytes that are not UTF-8 are read with U+FFFD in their place, never refused for it.
            $data = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException $e) {
            throw new SignatureVerificationError('The signed body is not JSON.', [], $e);
        }
        if (!$data instanceof \stdClass) {
            throw new SignatureVerificationError('The signed body is not a JSON object.');
        }
        return Model\Event::constructFrom($data);
    }

    private static function headerText(mixed $header): string
    {
        if (is_string($header)) {
            return $header;
        }
        if (is_array($header) && $header !== [] && array_filter($header, 'is_string') === $header) {
            return implode(',', $header);
        }
        throw new SignatureVerificationError('The Clouduxe-Signature header is missing.');
    }
}
