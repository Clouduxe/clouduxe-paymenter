<?php

declare(strict_types=1);

namespace Clouduxe;

/**
 * The default transport, on ext-curl. It never follows a redirect, speaks https only (http only when the client's base
 * URL is a localhost one), always verifies the server's certificate and name, and holds each attempt to its timeout.
 * Proxies come from the environment as libcurl reads them (https_proxy, no_proxy).
 */
final class CurlTransport implements Transport
{
    public function send(HttpRequest $request): HttpResponse
    {
        if (!function_exists('curl_init')) {
            throw new \LogicException('The Clouduxe SDK needs the curl extension (ext-curl), or a transport of your own.');
        }
        $headers = [];
        $ch = curl_init();
        // A local, deterministic failure: a LogicException, never a TransportFailure, so it is never retried.
        if ($ch === false) {
            throw new \LogicException('curl could not start a handle.');
        }
        $options = self::options($request);
        $options[CURLOPT_HEADERFUNCTION] = static function (mixed $handle, string $line) use (&$headers): int {
            $text = rtrim($line);
            if (str_starts_with($text, 'HTTP/')) {
                $headers = [];
            } elseif (($i = strpos($text, ':')) !== false) {
                $headers[strtolower(trim(substr($text, 0, $i)))] = trim(substr($text, $i + 1));
            }
            return strlen($line);
        };
        if (!curl_setopt_array($ch, $options)) {
            throw new \LogicException('curl refused an option this SDK sets.');
        }
        $body = curl_exec($ch);
        if (!is_string($body)) {
            $errno = curl_errno($ch);
            throw new TransportFailure('The request got no answer (curl error ' . $errno . ': ' . curl_error($ch) . ').', $errno === CURLE_OPERATION_TIMEDOUT, $errno);
        }
        return new HttpResponse((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $headers, $body);
    }

    /**
     * The curl options for a request, without the header callback.
     *
     * @internal
     * @return array<int, mixed>
     */
    public static function options(HttpRequest $request): array
    {
        $lines = $request->headerLines();
        // libcurl does not check header values: a line break would start a header of the caller's choosing.
        foreach ($lines as $line) {
            if (preg_match('/[\r\n\0]/', $line) === 1) {
                throw new \InvalidArgumentException('A request header holds a line break or a NUL; refused.');
            }
        }
        $protocols = $request->allowHttp ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS;
        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            // An empty Expect stops curl's own "Expect: 100-continue" on a larger body.
            CURLOPT_HTTPHEADER => [...$lines, 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_REDIR_PROTOCOLS => $protocols,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => (int) ceil($request->timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil(min(10.0, $request->timeout) * 1000),
            CURLOPT_NOSIGNAL => true,
        ];
        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }
        return $options;
    }
}
