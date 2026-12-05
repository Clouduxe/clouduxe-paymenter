<?php

declare(strict_types=1);

namespace Clouduxe;

use Clouduxe\Exception\WaitTimeoutError;
use Clouduxe\Generated\GeneratedClient;
use Clouduxe\Generated\Meta;
use Clouduxe\Internal\ApiKey;
use Clouduxe\Internal\Clock;
use Clouduxe\Internal\Options;
use Clouduxe\Internal\Requester;
use Clouduxe\Internal\SystemClock;

/**
 * The Clouduxe API client (spec 12): every resource of the API ($cx->services, $cx->orders, ...), plus waitForAction,
 * $cx->webhooks->verify() and testMode.
 *
 * The key comes from the apiKey option, else from the CLOUDUXE_API_KEY environment variable; no other variable is read.
 * The only header the SDK adds beyond the API's own is User-Agent: clouduxe-php/<version>: no telemetry.
 * Times are in seconds.
 */
final class Clouduxe extends GeneratedClient
{
    /** This release's version (the mirror's tag; see RELEASING.md). */
    public const VERSION = '1.0.0';

    /** The statuses after which an action never changes (spec 8.4). Any other, an unknown new one included, is waited on. */
    public const FINAL_ACTION_STATUSES = ['succeeded', 'failed', 'unknown'];

    /** waitForAction polls at most every 2 s (spec 7.2). */
    public const MIN_POLL_INTERVAL = 2.0;

    public const DEFAULT_WAIT = 600.0;

    public const DEFAULT_TIMEOUT = 30.0;

    public const DEFAULT_MAX_RETRIES = 3;

    public const DEFAULT_MAX_RETRY_AFTER = 60.0;

    private const OPTIONS = ['apiKey', 'version', 'baseUrl', 'timeout', 'maxRetries', 'maxRetryAfter', 'transport'];

    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** Webhook verification: $cx->webhooks->verify($rawBody, $signatureHeader, $secret). */
    public readonly Webhooks $webhooks;

    /** True for a cxk_test_ key (the sandbox); objects then carry livemode false. Informational only. */
    public readonly bool $testMode;

    /** The pinned API version, sent as Clouduxe-Version on every call. */
    public readonly string $apiVersion;

    private readonly Clock $clock;

    /**
     * @param array{apiKey?: string|false|null, version?: string, baseUrl?: string, timeout?: int|float, maxRetries?: int, maxRetryAfter?: int|float, transport?: Transport} $options
     *   apiKey: an API token (cxk_live_... or cxk_test_...); default CLOUDUXE_API_KEY.
     *   version: the dated API version to pin (Clouduxe-Version); default the version this release was built for.
     *   baseUrl: default https://api.clouduxe.com/v1; https only (http only for localhost), with no user name or password.
     *   timeout: each attempt's timeout in seconds; default 30 (longer than the API's 25 s rerun of a keyed write).
     *   maxRetries: retries of a retryable failure; default 3.
     *   maxRetryAfter: the longest Retry-After the SDK waits out itself, in seconds; a longer one throws at once. Default 60.
     *   transport: your own Transport; default CurlTransport.
     * @param Clock|null $clock @internal the tests' clock
     */
    public function __construct(#[\SensitiveParameter] array $options = [], ?Clock $clock = null)
    {
        Options::only($options, self::OPTIONS, 'new Clouduxe');
        $apiKey = $options['apiKey'] ?? null;
        // getenv() answers false when the variable is unset, so false and "" count as no key, as null does.
        if ($apiKey === null || $apiKey === false || $apiKey === '') {
            $env = getenv('CLOUDUXE_API_KEY');
            $apiKey = $env === false || $env === '' ? null : $env;
        }
        if ($apiKey === null) {
            throw new \InvalidArgumentException('No API key: pass the apiKey option or set CLOUDUXE_API_KEY.');
        }
        // never echoed, so a key pasted with a line break cannot reach a message or a log, and a line
        // break can never become a header of its own (libcurl does not check header values).
        if (!Options::headerSafe($apiKey)) {
            throw new \InvalidArgumentException('The API key holds a character an HTTP header cannot carry (printable ASCII, no spaces): check apiKey or CLOUDUXE_API_KEY.');
        }
        $version = $options['version'] ?? Meta::API_VERSION;
        if (!Options::headerSafe($version)) {
            throw new \InvalidArgumentException('version holds a character an HTTP header cannot carry (it is a date such as 2026-12-01).');
        }
        [$baseUrl, $allowHttp] = self::checkedBaseUrl($options['baseUrl'] ?? Meta::BASE_URL);
        $transport = $options['transport'] ?? new CurlTransport();
        if (!$transport instanceof Transport) {
            throw new \InvalidArgumentException('transport must implement the Transport interface of this package.');
        }
        $this->clock = $clock ?? new SystemClock();
        $key = new ApiKey($apiKey);
        parent::__construct(new Requester(
            $key,
            $version,
            $baseUrl,
            $allowHttp,
            Options::seconds('timeout', $options['timeout'] ?? null, self::DEFAULT_TIMEOUT),
            Options::count('maxRetries', $options['maxRetries'] ?? null, self::DEFAULT_MAX_RETRIES),
            Options::seconds('maxRetryAfter', $options['maxRetryAfter'] ?? null, self::DEFAULT_MAX_RETRY_AFTER, true),
            $transport,
            $this->clock,
        ));
        $this->webhooks = new Webhooks();
        $this->testMode = $key->isTest();
        $this->apiVersion = $version;
    }

    /**
     * The base URL without its trailing slashes, and whether plain http is allowed (a localhost URL only). No message
     * repeats the URL: it could hold a credential.
     *
     * @return array{0: string, 1: bool}
     */
    private static function checkedBaseUrl(#[\SensitiveParameter] mixed $raw): array
    {
        if (!Options::headerSafe($raw)) {
            throw new \InvalidArgumentException('baseUrl must be a URL with no spaces or line breaks.');
        }
        $u = parse_url($raw);
        if (!is_array($u) || !isset($u['scheme'], $u['host'])) {
            throw new \InvalidArgumentException('baseUrl is not a URL.');
        }
        // a user name or password in the URL would leak into an error and a log.
        if (isset($u['user']) || isset($u['pass'])) {
            throw new \InvalidArgumentException('baseUrl must not carry a user name or password.');
        }
        if (isset($u['query']) || isset($u['fragment'])) {
            throw new \InvalidArgumentException('baseUrl must not carry a query or a fragment.');
        }
        $scheme = strtolower($u['scheme']);
        $local = in_array(strtolower($u['host']), self::LOCAL_HOSTS, true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            throw new \InvalidArgumentException('baseUrl must be https: a token sent over plain HTTP must be treated as leaked.');
        }
        return [rtrim($raw, '/'), $scheme === 'http'];
    }

    /**
     * Polls an action every 2 s until it reaches succeeded, failed or unknown, and answers it. A failed or unknown action
     * is answered, not thrown: read its status and failure.
     *
     * @param array{timeout?: int|float, interval?: int|float} $options seconds: timeout (default 600), interval (default and least 2)
     * @throws WaitTimeoutError carrying the last action read, when the timeout runs out first
     */
    public function waitForAction(string $actionId, array $options = []): Model\Action
    {
        Options::only($options, ['timeout', 'interval'], 'waitForAction');
        $timeout = Options::seconds('timeout', $options['timeout'] ?? null, self::DEFAULT_WAIT);
        $interval = max(self::MIN_POLL_INTERVAL, Options::seconds('interval', $options['interval'] ?? null, self::MIN_POLL_INTERVAL));
        $deadline = $this->clock->now() + $timeout;
        while (true) {
            $action = $this->actions->get($actionId);
            if (in_array($action->status, self::FINAL_ACTION_STATUSES, true)) {
                return $action;
            }
            if ($this->clock->now() + $interval > $deadline) {
                $status = is_string($action->status) ? $action->status : 'without a status';
                throw new WaitTimeoutError('Action ' . $actionId . ' was still ' . $status . ' after ' . $timeout . ' s.', $action);
            }
            $this->clock->sleep($interval);
        }
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['apiVersion' => $this->apiVersion, 'testMode' => $this->testMode, 'apiKey' => '[redacted]'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A client carrying an API key is never serialized.');
    }
}
