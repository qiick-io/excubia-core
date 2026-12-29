<?php

declare(strict_types=1);

namespace Qiick\Excubia\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Qiick\Excubia\Configuration\ExcubiaConfigurationLoader;
use Qiick\Excubia\Contracts\RuntimeSamplerContract;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Services\RuntimeSamplerService;

/**
 * Registers `php artisan excubia:check`, `excubia:push`, `excubia:heartbeat` and
 * `excubia:push-runtime` when this package is installed in a Laravel app, schedules
 * the heartbeat every `schedule.heartbeatMinutes` (default 15) for the `laravel-scheduler-heartbeat` check, always
 * listens to the `Looping` event of a queue worker (once one is built) for the
 * `laravel-queue-workers` heartbeat (`QueueWorkerHeartbeatService`, one throttled cache write a minute
 * per worker queue), and registers the opt-in health endpoint, the opt-in runtime monitoring and the
 * opt-in exception capture. The provider does not boot the scanned project.
 *
 * The endpoint route exists only when `excubia.json` has `healthEndpoint.enabled: true` and
 * `EXCUBIA_HEALTH_SECRET` is set to at least 32 characters; enabled without a secret, or with a
 * shorter one, the route is not registered.
 * Runtime listeners and the `excubia:push-runtime` schedule (every
 * `schedule.pushRuntimeMinutes`, default 15) exist only when
 * `runtime.enabled` is true. The `reportable()` callback on the exception handler and its
 * context listeners exist only when `exceptions.enabled` is true; `excubia:push-runtime` is
 * scheduled when either is on. Otherwise nothing is listened to and nothing runs.
 * An invalid `excubia.json` disables all of them: booting the app never fails on Excubia config.
 *
 * ponytail: this reads `excubia.json` once per boot (one small file); with
 * `route:cache` the route is baked into the cache when it is built.
 *
 * @internal
 */
final class ExcubiaServiceProvider extends ServiceProvider
{
    /**
     * The runtime sampler is a container binding so tests can swap in a
     * deterministic one (#230); an app's own binding wins.
     *
     * @internal
     */
    public function register(): void
    {
        $this->app->singletonIf(RuntimeSamplerContract::class, RuntimeSamplerService::class);
    }

    /** @internal */
    public function boot(): void
    {
        $this->commands([
            ExcubiaCheckCommand::class,
            ExcubiaPushCommand::class,
            ExcubiaHeartbeatCommand::class,
            ExcubiaPushRuntimeCommand::class,
        ]);

        $configuration = $this->configuration();
        $heartbeatIntervalMinutes = $configuration->heartbeatIntervalMinutes ?? ExcubiaConfigurationData::DEFAULT_INTERVAL_MINUTES;

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($heartbeatIntervalMinutes): void {
            $schedule->command('excubia:heartbeat')->cron(self::everyMinutes($heartbeatIntervalMinutes));
        });

        QueueWorkerHeartbeatService::register($this->app);

        if ($configuration === null) {
            return;
        }

        $this->registerHealthEndpoint($configuration);
        $this->registerRuntimeMonitoring($configuration);
        $this->registerExceptionCapture($configuration);
        $this->schedulePushRuntime($configuration);
    }

    /** @internal */
    private function configuration(): ?ExcubiaConfigurationData
    {
        try {
            return (new ExcubiaConfigurationLoader)->load(null, $this->app->basePath());
        } catch (InvalidConfigurationException) {
            return null;
        }
    }

    /** @internal */
    private function registerHealthEndpoint(ExcubiaConfigurationData $configuration): void
    {
        if ($this->app->routesAreCached() || ! $configuration->isHealthEndpointEnabled || HealthEndpointService::secret() === null) {
            return;
        }

        $this->app->make('router')
            ->get($configuration->healthEndpointPath, HealthEndpointService::class)
            ->middleware(HealthEndpointService::THROTTLE_MIDDLEWARE)
            ->name('excubia.health');
    }

    /** @internal */
    private function registerRuntimeMonitoring(ExcubiaConfigurationData $configuration): void
    {
        if (! $configuration->runtime->isEnabled) {
            return;
        }

        RuntimeCollectorService::register($this->app, $configuration->runtime);
    }

    /** @internal */
    private function registerExceptionCapture(ExcubiaConfigurationData $configuration): void
    {
        if (! $configuration->exceptions->isEnabled) {
            return;
        }

        ExceptionCollectorService::register($this->app, $configuration->exceptions);
    }

    /**
     * One `excubia:push-runtime` sends both buffers, so it is scheduled when
     * either opt-in is on. Between two runs the data waits in the buffers on disk.
     *
     * @internal
     */
    private function schedulePushRuntime(ExcubiaConfigurationData $configuration): void
    {
        if (! $configuration->runtime->isEnabled && ! $configuration->exceptions->isEnabled) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($configuration): void {
            $schedule->command('excubia:push-runtime')->cron(self::everyMinutes($configuration->pushRuntimeIntervalMinutes));
        });
    }

    /** @internal */
    private static function everyMinutes(int $minutes): string
    {
        return ($minutes === 1 ? '*' : '*/'.$minutes).' * * * *';
    }
}
