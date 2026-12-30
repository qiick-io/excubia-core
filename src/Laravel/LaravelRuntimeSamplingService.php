<?php

declare(strict_types=1);

namespace Qiick\Excubia\Laravel;

use DateTimeImmutable;
use Illuminate\Contracts\Foundation\Application;
use Qiick\Excubia\Contracts\DiskSpaceContract;
use Qiick\Excubia\Contracts\HttpClientContract;
use Qiick\Excubia\Contracts\RuntimeSamplerContract;
use Qiick\Excubia\Contracts\ServerResourcesContract;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Data\RuntimeConfigurationData;
use Qiick\Excubia\Enums\RuntimeTypeEnum;
use Qiick\Excubia\Services\DiskSpaceService;
use Qiick\Excubia\Services\HealthCheckRunnerService;
use Qiick\Excubia\Services\HealthSampleService;
use Qiick\Excubia\Services\RuntimeBufferService;
use Qiick\Excubia\Services\ServerMetricsService;
use Qiick\Excubia\Services\ServerResourcesService;
use Qiick\Excubia\Services\SymfonyHttpClientService;
use Throwable;

/**
 * Adds local machine and health samples before either telemetry delivery path drains the buffer.
 *
 * @internal
 */
final class LaravelRuntimeSamplingService
{
    /** @internal */
    public function __construct(private readonly Application $application) {}

    /**
     * Samples against the original run budget before any batches are claimed.
     *
     * @internal
     */
    public function sample(ExcubiaConfigurationData $configuration, RuntimeConfigurationData $runtime, RuntimeBufferService $buffer, DateTimeImmutable $now, float $startedAtMs): void
    {
        $this->sampleServer($runtime, $buffer, $now->getTimestamp());
        $this->sampleHealth($configuration, $runtime, $buffer, $now, $startedAtMs);
    }

    /**
     * Append one `server` sample when the type is on and sampled. The disk
     * is the one that holds `storage/`. A failure here never stops the push:
     * monitoring must not break the command.
     *
     * @internal
     */
    private function sampleServer(RuntimeConfigurationData $runtime, RuntimeBufferService $buffer, int $timestamp): void
    {
        $sampleRate = $runtime->sampleRate(RuntimeTypeEnum::Server);

        if (! $runtime->isTypeEnabled(RuntimeTypeEnum::Server) || ! $this->isSampled($sampleRate)) {
            return;
        }

        try {
            $sampler = new ServerMetricsService(
                $this->bound(ServerResourcesContract::class) ?? new ServerResourcesService,
                $this->diskSpace(),
            );
            $buffer->append([$sampler->aggregate($this->serverIdentity($runtime), $this->application->storagePath(), $sampleRate, $timestamp)]);
        } catch (Throwable) {
            // The server sample is best effort; the buffered data is still sent.
        }
    }

    /**
     * Append one `health` aggregate per configured check when the type is
     * on, sampled, and this minute has no sample yet. Each check gets a
     * posture with only its own probes, so the time of a slow probe is
     * charged to its check. A failure here never stops the push.
     *
     * @internal
     */
    private function sampleHealth(ExcubiaConfigurationData $configuration, RuntimeConfigurationData $runtime, RuntimeBufferService $buffer, DateTimeImmutable $now, float $startedAtMs): void
    {
        $sampleRate = $runtime->sampleRate(RuntimeTypeEnum::Health);
        $minute = gmdate('Y-m-d\TH:i', $now->getTimestamp());
        $minutePath = $this->application->storagePath('excubia'.DIRECTORY_SEPARATOR.'runtime'.DIRECTORY_SEPARATOR.'health-minute');

        if (! $runtime->isTypeEnabled(RuntimeTypeEnum::Health) || (is_file($minutePath) && file_get_contents($minutePath) === $minute) || ! $this->isSampled($sampleRate)) {
            return;
        }

        try {
            $posture = new LaravelPostureService($this->diskSpace());
            $runner = new HealthCheckRunnerService($this->httpClient(), $now);
            $snapshot = new ProjectSnapshotData(null, null, [], [], null);
            $sampler = new HealthSampleService($runtime->healthCheckBudgetMs, $runtime->healthTotalBudgetMs, self::clockMs(...));
            $buffer->append($sampler->aggregates(
                $runtime->healthCheckIds,
                fn (string $checkId) => $runner->runCheck($snapshot->withLaravelPosture($posture->collect($this->application, $now, $configuration, [$checkId])), $configuration, $checkId),
                $startedAtMs,
                $this->serverIdentity($runtime),
                $sampleRate,
                $now->getTimestamp(),
            ));
            file_put_contents($minutePath, $minute);
        } catch (Throwable) {
            // The health sample is best effort; the buffered data is still sent.
        }
    }

    /**
     * The server name of `server` and `health` aggregates: the configured
     * name, else a hash of the hostname and the app key, never the hostname.
     *
     * @internal
     */
    private function serverIdentity(RuntimeConfigurationData $runtime): string
    {
        $applicationKey = $this->application->make('config')->get('app.key');
        $hostname = gethostname();

        return ServerMetricsService::serverIdentity($runtime->serverName, is_string($hostname) ? $hostname : '', is_string($applicationKey) ? $applicationKey : '');
    }

    /** @internal */
    private function diskSpace(): DiskSpaceContract
    {
        return $this->bound(DiskSpaceContract::class) ?? new DiskSpaceService;
    }

    /**
     * True for a run that takes the sample: always at rate 1, never at 0,
     * else the container's `RuntimeSamplerContract` draws.
     *
     * @internal
     */
    private function isSampled(float $sampleRate): bool
    {
        if ($sampleRate >= 1.0) {
            return true;
        }

        return $sampleRate > 0.0 && $this->application->make(RuntimeSamplerContract::class)->isSampled($sampleRate);
    }

    /** @internal */
    public static function clockMs(): float
    {
        return hrtime(true) / 1_000_000;
    }

    /**
     * The container binding when there is one (tests bind a fake), else the
     * Symfony client with the push timeouts and retries.
     *
     * @internal
     */
    private function httpClient(): HttpClientContract
    {
        return $this->bound(HttpClientContract::class) ?? new SymfonyHttpClientService;
    }

    /**
     * The container binding of an interface, when there is one of that type.
     *
     * @template TContract of object
     *
     * @param  class-string<TContract>  $contract
     * @return TContract|null
     *
     * @internal
     */
    private function bound(string $contract): ?object
    {
        if (! $this->application->bound($contract)) {
            return null;
        }

        $instance = $this->application->make($contract);

        return $instance instanceof $contract ? $instance : null;
    }
}
