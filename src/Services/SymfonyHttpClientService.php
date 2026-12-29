<?php

declare(strict_types=1);

namespace Qiick\Excubia\Services;

use Qiick\Excubia\Contracts\HttpClientContract;
use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Symfony HTTP client used outside tests.
 *
 * Idle timeout is 5 seconds and the whole request may take 15 seconds.
 * Two retries use backoff (200 ms, then 400 ms), or the `Retry-After` the
 * server sends; a response asking to wait longer than
 * MAX_RETRY_AFTER_SECONDS is not retried (`retryStrategy()`). Symfony
 * already reads HTTPS_PROXY. ponytail: retry count is fixed; raise it here if a source
 * needs more than two attempts.
 *
 * @internal
 */
final class SymfonyHttpClientService implements HttpClientContract
{
    /**
     * The flags Symfony HttpClient encodes a `json` body with (its
     * `HttpClientTrait::jsonEncode()` default). It escapes `/`, `<`, `>`,
     * `&`, quotes and non-ASCII characters, so a body can be larger than the
     * same data written with `JSON_UNESCAPED_*`. RuntimeBufferService
     * measures batches with these flags (#249); a test pins them to the
     * real request body.
     *
     * @internal
     */
    public const JSON_BODY_FLAGS = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * The longest `Retry-After` honoured inside one request. Two retries of
     * this wait still fit in `max_duration` (15 s); a longer one would end
     * in a timeout that hides the status (#256).
     *
     * @internal
     */
    public const MAX_RETRY_AFTER_SECONDS = 5;

    /**
     * Largest response body accepted from a data source or from excubia-app.
     *
     * @internal
     */
    public const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /**
     * GET may follow a few redirects; each hop is checked against the HTTPS rule.
     *
     * @internal
     */
    public const MAX_GET_REDIRECTS = 5;

    private readonly HttpClientInterface $httpClient;

    /** @internal */
    public function __construct(?HttpClientInterface $httpClient = null)
    {
        $this->httpClient = $httpClient ?? new RetryableHttpClient(
            HttpClient::create(self::defaultOptions()),
            self::retryStrategy(),
            2,
        );
    }

    /**
     * Symfony's generic strategy (200 ms backoff, doubled, at most 1 s),
     * except that a response with a `Retry-After` above
     * MAX_RETRY_AFTER_SECONDS is returned as is: the caller sees its status
     * (`excubia-app did not accept … (HTTP 429)`) at once instead of a
     * timeout after a wait that cannot fit in `max_duration`.
     *
     * @internal
     */
    public static function retryStrategy(): GenericRetryStrategy
    {
        return new class(delayMs: 200, multiplier: 2.0, maxDelayMs: 1000, jitter: 0.0) extends GenericRetryStrategy
        {
            public function shouldRetry(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): ?bool
            {
                $retryAfterValues = $context->getHeaders()['retry-after'] ?? [];
                $retryAfter = is_array($retryAfterValues) ? ($retryAfterValues[0] ?? null) : null;

                if ($exception === null && is_string($retryAfter) && SymfonyHttpClientService::retryAfterSeconds($retryAfter) > SymfonyHttpClientService::MAX_RETRY_AFTER_SECONDS) {
                    return false;
                }

                return parent::shouldRetry($context, $responseContent, $exception);
            }
        };
    }

    /**
     * Seconds to wait from a `Retry-After` header: delay seconds or an
     * HTTP date. 0 when the value is neither.
     *
     * @internal
     */
    public static function retryAfterSeconds(string $retryAfter): int
    {
        if (is_numeric($retryAfter)) {
            return max(0, (int) ceil((float) $retryAfter));
        }

        $time = strtotime($retryAfter);

        return $time === false ? 0 : max(0, $time - time());
    }

    /**
     * @return array{timeout: float, max_duration: float, headers: array<string, string>}
     *
     * @internal
     */
    public static function defaultOptions(): array
    {
        return [
            'timeout' => 5.0,
            'max_duration' => 15.0,
            'headers' => [
                'User-Agent' => 'qiick-excubia',
                'Accept' => 'application/json',
            ],
        ];
    }

    /**
     * HTTPS, or plain HTTP to a loopback host so `excubia push` can reach
     * an `excubia-app` running on the same machine.
     *
     * @internal
     */
    public static function isSecureUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($scheme) || ! is_string($host) || $host === '') {
            return false;
        }

        if (strtolower($scheme) === 'https') {
            return true;
        }

        return strtolower($scheme) === 'http' && in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** @internal */
    public function getJson(string $url, array $queryParameters = [], array $headers = []): array
    {
        $target = $url;

        if ($queryParameters !== []) {
            $target .= (str_contains($url, '?') ? '&' : '?').http_build_query($queryParameters);
        }

        return $this->request('GET', $target, null, $headers);
    }

    /**
     * Redirects are not followed: a 307 or 308 would resend the payload to
     * the `Location` host, possibly over plain HTTP, after the HTTPS check.
     * A redirect answers as a non-2xx status instead.
     *
     * @internal
     */
    public function postJson(string $url, array $payload, array $headers = []): array
    {
        return $this->request('POST', $url, $payload, $headers);
    }

    /**
     * `postJson()` with exactly one attempt and no HTTP retries, for a
     * request that is itself a fallback (`ReportPushService` on an
     * excubia-app from before `/api/v1`). Kept off `HttpClientContract` so
     * implementations written against its three-argument `postJson()` still load.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @return array<int|string, mixed>
     *
     * @throws DataSourceUnavailableException
     *
     * @internal
     */
    public function postJsonOnce(string $url, array $payload, array $headers = []): array
    {
        return $this->request('POST', $url, $payload, $headers, shouldRetry: false);
    }

    /**
     * One attempt through `$httpClient` when it is this transport or its
     * verbose decorator; any other implementation gets its normal `postJson()`.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @return array<int|string, mixed>
     *
     * @throws DataSourceUnavailableException
     *
     * @internal
     */
    public static function postJsonOnceThrough(HttpClientContract $httpClient, string $url, array $payload, array $headers = []): array
    {
        if ($httpClient instanceof self || $httpClient instanceof NotifyingHttpClientService) {
            return $httpClient->postJsonOnce($url, $payload, $headers);
        }

        return $httpClient->postJson($url, $payload, $headers);
    }

    /**
     * The URL without its `user:password@` part, for messages and logs.
     *
     * @internal
     */
    public static function redactedUrl(string $url): string
    {
        return preg_replace('#^([a-z][a-z0-9+.-]*://)[^/?\#@]*@#i', '$1', $url) ?? $url;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, string>  $headers
     * @return array<int|string, mixed>
     *
     * @internal
     */
    private function request(string $method, string $url, ?array $payload, array $headers, bool $shouldRetry = true): array
    {
        if (! self::isSecureUrl($url)) {
            throw new DataSourceUnavailableException('http', 'Requests are sent over HTTPS only (plain HTTP only to localhost).');
        }

        $currentUrl = $url;
        $redirectsFollowed = 0;
        $status = 0;
        $contents = '';

        while (true) {
            $options = [
                'headers' => $headers,
                'max_redirects' => 0,
                'on_progress' => function (int $downloadedBytes, int $downloadSize): void {
                    if ($downloadedBytes > self::MAX_RESPONSE_BYTES || $downloadSize > self::MAX_RESPONSE_BYTES) {
                        throw new DataSourceUnavailableException('http', 'The data source response is too large.');
                    }
                },
            ];

            if ($payload !== null) {
                $options['json'] = $payload;
            }

            // Only RetryableHttpClient knows `max_retries`; a plain client rejects the option and does not retry anyway.
            if (! $shouldRetry && $this->httpClient instanceof RetryableHttpClient) {
                $options['max_retries'] = 0;
            }

            try {
                $response = $this->httpClient->request($method, $currentUrl, $options);
                $status = $response->getStatusCode();
                $finalUrl = $response->getInfo('url');

                if (is_string($finalUrl) && $finalUrl !== '' && ! self::isSecureUrl($finalUrl)) {
                    throw new DataSourceUnavailableException('http', 'Requests are sent over HTTPS only (plain HTTP only to localhost).');
                }

                if ($payload === null && $status >= 300 && $status < 400) {
                    $location = $response->getHeaders(false)['location'][0] ?? '';

                    if ($location === '') {
                        throw new DataSourceUnavailableException('http', 'The data source returned HTTP '.$status.'.', httpStatus: $status);
                    }

                    if ($redirectsFollowed >= self::MAX_GET_REDIRECTS) {
                        throw new DataSourceUnavailableException('http', 'The data source returned HTTP '.$status.'.', httpStatus: $status);
                    }

                    $nextUrl = self::resolveRedirectUrl($currentUrl, $location);

                    if (! self::isSecureUrl($nextUrl)) {
                        throw new DataSourceUnavailableException('http', 'Requests are sent over HTTPS only (plain HTTP only to localhost).');
                    }

                    if (self::redirectChangesOrigin($currentUrl, $nextUrl)) {
                        unset($headers['Authorization'], $headers['authorization'], $headers['Proxy-Authorization'], $headers['proxy-authorization']);
                    }

                    $currentUrl = $nextUrl;
                    $redirectsFollowed++;

                    continue;
                }

                $contents = '';

                foreach ($this->httpClient->stream($response) as $chunk) {
                    if ($chunk->isTimeout()) {
                        continue;
                    }

                    $contents .= $chunk->getContent();

                    if (strlen($contents) > self::MAX_RESPONSE_BYTES) {
                        $response->cancel();

                        throw new DataSourceUnavailableException('http', 'The data source response is too large.');
                    }
                }
            } catch (DataSourceUnavailableException $exception) {
                throw $exception;
            } catch (TransportExceptionInterface $exception) {
                $previous = $exception->getPrevious();

                // Symfony wraps a throw from on_progress in a transport exception.
                if ($previous instanceof DataSourceUnavailableException) {
                    throw $previous;
                }

                throw new DataSourceUnavailableException('http', 'The data source did not respond.', $exception);
            }

            break;
        }

        if ($status < 200 || $status >= 300) {
            throw new DataSourceUnavailableException('http', 'The data source returned HTTP '.$status.'.', httpStatus: $status);
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new DataSourceUnavailableException('http', 'The data source did not return JSON.', $exception);
        }

        if (! is_array($decoded)) {
            throw new DataSourceUnavailableException('http', 'The data source did not return a JSON object or list.');
        }

        return $decoded;
    }

    /**
     * Resolve a Location header against the URL that returned it.
     *
     * @internal
     */
    private static function resolveRedirectUrl(string $currentUrl, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($currentUrl);
        $scheme = is_string($parts['scheme'] ?? null) ? $parts['scheme'] : 'https';
        $host = is_string($parts['host'] ?? null) ? $parts['host'] : '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $origin = $scheme.'://'.$host.$port;

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '/';
        $directory = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/') + 1) : '/';

        return $origin.$directory.$location;
    }

    /**
     * True when a redirect leaves the scheme or host that received the token.
     *
     * @internal
     */
    private static function redirectChangesOrigin(string $currentUrl, string $nextUrl): bool
    {
        return strtolower((string) parse_url($currentUrl, PHP_URL_SCHEME)) !== strtolower((string) parse_url($nextUrl, PHP_URL_SCHEME))
            || strtolower((string) parse_url($currentUrl, PHP_URL_HOST)) !== strtolower((string) parse_url($nextUrl, PHP_URL_HOST));
    }
}
