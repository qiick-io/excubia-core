<?php

declare(strict_types=1);

namespace Qiick\Excubia\Laravel;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Foundation\Application;
use Qiick\Excubia\Configuration\ExcubiaConfigurationLoader;
use Qiick\Excubia\Data\LaravelReportData;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Exceptions\LockfileNotFoundException;
use Qiick\Excubia\Renderers\JsonReportRenderer;
use Qiick\Excubia\Services\HealthCheckRunnerService;
use Qiick\Excubia\Services\SymfonyHttpClientService;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Runs Excubia in a booted Laravel app for consumers that store reports locally.
 *
 * @api
 */
final class LaravelReportService
{
    /** Supply a Symfony client to fake public data sources in integration tests. */
    public function __construct(private readonly ?HttpClientInterface $httpClient = null) {}

    /**
     * Scans the app's base path, including live Laravel posture with the configured connections and queues.
     * Reads public data sources and may update the response cache. Does not push the report.
     *
     * @throws InvalidConfigurationException
     * @throws LockfileNotFoundException
     */
    public function report(Application $application, ?string $configPath = null, ?DateTimeImmutable $at = null): LaravelReportData
    {
        $at ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $projectRoot = $application->basePath();
        $configuration = (new ExcubiaConfigurationLoader)->load($configPath, $projectRoot);
        $posture = (new LaravelPostureService)->collect($application, $at, $configuration);
        $result = (new HealthCheckRunnerService(new SymfonyHttpClientService($this->httpClient), $at))
            ->run($projectRoot, $configuration, null, null, false, false, $posture);

        return new LaravelReportData((new JsonReportRenderer)->toArray($result['report']));
    }
}
