<?php

declare(strict_types=1);

namespace Qiick\Excubia\Services;

use DateTimeImmutable;
use DateTimeZone;
use Qiick\Excubia\Contracts\HttpClientContract;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\HealthReportData;
use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Renderers\JsonReportRenderer;

/**
 * Sends a report, a batch of runtime aggregates or a batch of exception
 * groups to the user's own
 * `excubia-app` (`docs/SPEC.md` section 13).
 *
 * The envelope (`docs/push-schema.json`) carries a fresh `batchId`, so a
 * send the HTTP client retries is stored once by the app. The token goes
 * in the `Authorization` header only; it is never part of a message,
 * the URL or the payload.
 *
 * The endpoints live under `/api/v1` from 1.0.0-rc.4. An excubia-app from
 * before that answers `404` there, so `send()` repeats the request once on
 * the old path without `/v1` (`legacyPath()`), on the same host and with
 * the same `batchId`, which the app stores once. That fallback is a single
 * attempt without HTTP retries; a failed batch waits for the next run.
 *
 * @internal
 */
final class ReportPushService
{
    /** @internal */
    public const PROTOCOL_VERSION = 1;

    /** @internal */
    public const REPORTS_PATH = '/api/v1/reports';

    /** @internal */
    public const RUNTIME_PATH = '/api/v1/runtime';

    /** @internal */
    public const RUNTIME_TYPE = 'runtime';

    /** @internal */
    public const RUNTIME_BUCKET_SECONDS = 60;

    /** @internal */
    public const EXCEPTIONS_PATH = '/api/v1/exceptions';

    /** @internal */
    public const EXCEPTIONS_TYPE = 'exceptions';

    /** @internal */
    public function __construct(private readonly HttpClientContract $httpClient) {}

    /**
     * A token from the process environment can only be sent to a destination
     * from that environment. The scanned project controls its config file.
     *
     * @param  array<string, string>|null  $environment  null reads the process environment
     * @return array{url: string|null, token: string|null}
     *
     * @internal
     */
    public static function resolveDestination(ExcubiaConfigurationData $configuration, #[\SensitiveParameter] ?array $environment = null): array
    {
        $url = self::environmentValue('EXCUBIA_APP_URL', $environment);
        $token = self::environmentValue('EXCUBIA_APP_TOKEN', $environment);

        return [
            'url' => $url ?? ($token === null ? $configuration->appUrl : null),
            'token' => $token ?? $configuration->appToken,
        ];
    }

    /**
     * @param  array<string, string>|null  $environment
     *
     * @internal
     */
    private static function environmentValue(string $name, #[\SensitiveParameter] ?array $environment): ?string
    {
        $value = $environment === null ? getenv($name) : ($environment[$name] ?? null);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @return string the batch id that was sent
     *
     * @throws InvalidConfigurationException when the URL or token is missing, or the URL is not HTTPS
     * @throws DataSourceUnavailableException when the app rejects the token or does not accept the report
     *
     * @internal
     */
    public function push(
        HealthReportData $report,
        ?string $appUrl,
        #[\SensitiveParameter]
        ?string $appToken,
        DateTimeImmutable $sentAt,
    ): string {
        $batchId = self::newBatchId();

        $this->send(self::REPORTS_PATH, 'the report', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'batchId' => $batchId,
            'sentAt' => self::sentAt($sentAt),
            'report' => (new JsonReportRenderer)->toArray($report),
        ], $appUrl, $appToken);

        return $batchId;
    }

    /**
     * Send one batch of runtime aggregates (`docs/runtime-schema.json`) to
     * `POST {url}/api/v1/runtime`. The caller owns the batch id, so a batch that
     * failed earlier is sent again with the same id and stored once.
     * `$release` is the release at send time (`ReleaseService`), and
     * `$environment` the Laravel environment of the sending app (#203).
     *
     * @param  list<array<string, mixed>>  $aggregates
     *
     * @throws InvalidConfigurationException when the URL or token is missing, or the URL is not HTTPS
     * @throws DataSourceUnavailableException when the app rejects the token or does not accept the batch
     *
     * @internal
     */
    public function pushRuntime(
        array $aggregates,
        string $batchId,
        ?string $appUrl,
        #[\SensitiveParameter]
        ?string $appToken,
        DateTimeImmutable $sentAt,
        ?string $release = null,
        ?string $environment = null,
    ): void {
        $this->send(self::RUNTIME_PATH, 'the runtime batch', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'type' => self::RUNTIME_TYPE,
            'batchId' => $batchId,
            'sentAt' => self::sentAt($sentAt),
            'runtime' => ['bucketSeconds' => self::RUNTIME_BUCKET_SECONDS] + self::release($release) + self::environment($environment) + ['aggregates' => $aggregates],
        ], $appUrl, $appToken);
    }

    /**
     * Send one batch of exception groups (`docs/exception-schema.json`) to
     * `POST {url}/api/v1/exceptions`, with the same envelope rules as runtime
     * batches: the caller owns the batch id and resends it unchanged.
     *
     * @param  list<array<string, mixed>>  $groups
     *
     * @throws InvalidConfigurationException when the URL or token is missing, or the URL is not HTTPS
     * @throws DataSourceUnavailableException when the app rejects the token or does not accept the batch
     *
     * @internal
     */
    public function pushExceptions(
        array $groups,
        string $batchId,
        ?string $appUrl,
        #[\SensitiveParameter]
        ?string $appToken,
        DateTimeImmutable $sentAt,
        ?string $release = null,
    ): void {
        $this->send(self::EXCEPTIONS_PATH, 'the exception batch', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'type' => self::EXCEPTIONS_TYPE,
            'batchId' => $batchId,
            'sentAt' => self::sentAt($sentAt),
            'exceptions' => self::release($release) + ['groups' => $groups],
        ], $appUrl, $appToken);
    }

    /**
     * The optional `release` of a runtime or exception batch: one value for
     * the whole batch, omitted when unknown. Fingerprints do not include it.
     *
     * @return array{release?: string}
     *
     * @internal
     */
    private static function release(?string $release): array
    {
        return $release === null ? [] : ['release' => $release];
    }

    /**
     * The optional `environment` of a runtime batch (#203), omitted when
     * unknown or not a short name (`HealthReportData::ENVIRONMENT_PATTERN`).
     *
     * @return array{environment?: string}
     *
     * @internal
     */
    private static function environment(?string $environment): array
    {
        $name = HealthReportData::environmentName($environment);

        return $name === null ? [] : ['environment' => $name];
    }

    /**
     * Random UUID version 4.
     *
     * @internal
     */
    public static function newBatchId(): string
    {
        return self::uuidVersion4(random_bytes(16));
    }

    /**
     * The batch id of one half of a batch the app answered `413` to (#249):
     * the first 16 bytes of sha256(`<parent>:<half>`) as a UUID version 4.
     * The same parent and half always give the same id, so a half that is
     * retried after a failure, or split again after a crash, keeps its id
     * and the app still stores it once.
     *
     * @param  int<1, 2>  $half
     *
     * @internal
     */
    public static function derivedBatchId(string $parentBatchId, int $half): string
    {
        return self::uuidVersion4(substr(hash('sha256', $parentBatchId.':'.$half, true), 0, 16));
    }

    /**
     * 16 bytes as a lowercase UUID with the version 4 and RFC 4122 variant bits set.
     *
     * @internal
     */
    private static function uuidVersion4(string $bytes): string
    {
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param  array<string, mixed>  $envelope
     *
     * @throws InvalidConfigurationException
     * @throws DataSourceUnavailableException
     *
     * @internal
     */
    private function send(
        string $path,
        string $subject,
        array $envelope,
        ?string $appUrl,
        #[\SensitiveParameter]
        ?string $appToken,
    ): void {
        if ($appUrl === null || $appUrl === '') {
            throw new InvalidConfigurationException('No excubia-app URL. Set EXCUBIA_APP_URL when using EXCUBIA_APP_TOKEN, or configure both app.url and app.token in excubia.json.');
        }

        if ($appToken === null || $appToken === '') {
            throw new InvalidConfigurationException('No project token. Set EXCUBIA_APP_TOKEN or app.token in excubia.json.');
        }

        if (! SymfonyHttpClientService::isSecureUrl($appUrl)) {
            throw new InvalidConfigurationException('The excubia-app URL must use HTTPS (plain HTTP only for localhost).');
        }

        $baseUrl = rtrim($appUrl, '/');
        $endpoint = $baseUrl.$path;
        $headers = ['Authorization' => 'Bearer '.$appToken];

        try {
            try {
                $this->httpClient->postJson($endpoint, $envelope, $headers);
            } catch (DataSourceUnavailableException $exception) {
                if ($exception->httpStatus !== 404) {
                    throw $exception;
                }

                $endpoint = $baseUrl.self::legacyPath($path);
                SymfonyHttpClientService::postJsonOnceThrough($this->httpClient, $endpoint, $envelope, $headers);
            }
        } catch (DataSourceUnavailableException $exception) {
            throw new DataSourceUnavailableException('excubia-app', $this->failureMessage($endpoint, $subject, $exception), $exception, $exception->httpStatus);
        }
    }

    /**
     * The path an excubia-app older than `/api/v1` serves: `/api/v1/runtime`
     * becomes `/api/runtime`. excubia-app keeps those paths as deprecated
     * aliases until 2.0. ponytail: this fallback costs one extra request per
     * push to an old app; remove it in 2.0 together with the aliases.
     *
     * @internal
     */
    private static function legacyPath(string $path): string
    {
        return '/api'.substr($path, strlen('/api/v1'));
    }

    /** @internal */
    private static function sentAt(DateTimeImmutable $sentAt): string
    {
        return $sentAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** @internal */
    private function failureMessage(string $endpoint, string $subject, DataSourceUnavailableException $exception): string
    {
        if ($exception->httpStatus === 401 || $exception->httpStatus === 403) {
            return 'excubia-app rejected the project token (HTTP '.$exception->httpStatus.'). Check EXCUBIA_APP_TOKEN or app.token.';
        }

        if ($exception->httpStatus !== null) {
            return 'excubia-app did not accept '.$subject.' (HTTP '.$exception->httpStatus.').';
        }

        return 'excubia-app could not be reached at '.SymfonyHttpClientService::redactedUrl($endpoint).': '.$exception->getMessage();
    }
}
