<?php

declare(strict_types=1);

namespace Qiick\Excubia\Laravel;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Foundation\Application;
use Qiick\Excubia\Configuration\ExcubiaConfigurationLoader;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\LocalTelemetryDrainData;
use Qiick\Excubia\Data\LocalTelemetryOptionsData;
use Qiick\Excubia\Data\RuntimeConfigurationData;
use Qiick\Excubia\Data\RuntimeTypeData;
use Qiick\Excubia\Enums\RuntimeTypeEnum;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Services\RuntimeBufferService;

/**
 * Registers and drains Excubia telemetry for Laravel consumers that store it in process.
 *
 * @api
 */
final class LocalTelemetryService
{
    /** @return list<RuntimeTypeData> */
    public function runtimeTypes(): array
    {
        return array_map(
            static fn (RuntimeTypeEnum $type): RuntimeTypeData => new RuntimeTypeData($type->value, $type->configurationKey()),
            RuntimeTypeEnum::cases(),
        );
    }

    /**
     * Checks the configuration file and runtime overrides before a drain. This
     * only reads configuration and does not register collectors or access buffers.
     *
     * @throws InvalidConfigurationException
     */
    public function validateOptions(Application $application, LocalTelemetryOptionsData $options): void
    {
        $this->loadConfiguration($application, $options);
    }

    /**
     * Respects the file's runtime and exception opt-ins and keeps any collectors already registered
     * on this application by the provider or by a previous call.
     *
     * @throws InvalidConfigurationException
     */
    public function register(Application $application, LocalTelemetryOptionsData $options): void
    {
        $configuration = $this->loadConfiguration($application, $options);
        $runtime = $this->runtimeConfiguration($configuration->runtime, $options);

        if ($runtime->isEnabled && ! $application->bound(RuntimeCollectorService::class)) {
            RuntimeCollectorService::register($application, $runtime);
        }

        if ($configuration->exceptions->isEnabled && ! $application->bound(ExceptionCollectorService::class)) {
            ExceptionCollectorService::register($application, $configuration->exceptions);
        }
    }

    /**
     * Optionally samples this machine, then passes claimed runtime and exception batches oldest first
     * within each buffer. Existing batches are delivered even when collection or sampling is off.
     * Return true for a new insert or false for an already-stored batch. Both acknowledge the batch.
     * Throw on storage failure to stop the drain and retain that batch and later batches for retry.
     *
     * @param  Closure(string, list<array<string, mixed>>): bool  $storeRuntime  Batch ID and runtime aggregates.
     * @param  Closure(string, list<array<string, mixed>>): bool  $storeExceptions  Batch ID and exception groups.
     *
     * @throws InvalidConfigurationException
     */
    public function drain(
        Application $application,
        LocalTelemetryOptionsData $options,
        Closure $storeRuntime,
        Closure $storeExceptions,
        bool $shouldSample = true,
        ?DateTimeImmutable $at = null,
    ): LocalTelemetryDrainData {
        $startedAtMs = LaravelRuntimeSamplingService::clockMs();
        $configuration = $this->loadConfiguration($application, $options);
        $runtime = $this->runtimeConfiguration($configuration->runtime, $options);
        $runtimeBuffer = new RuntimeBufferService($application->storagePath('excubia/runtime'), $runtime->bufferMaxBytes);

        if ($shouldSample && $runtime->isEnabled) {
            $at ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
            (new LaravelRuntimeSamplingService($application))->sample($configuration, $runtime, $runtimeBuffer, $at, $startedAtMs);
        }

        $runtimeCount = $this->drainBuffer($runtimeBuffer, static fn (string $path): array => $runtimeBuffer->read($path), $storeRuntime);

        $exceptionBuffer = new RuntimeBufferService($application->storagePath('excubia/exceptions'), $configuration->exceptions->bufferMaxBytes);
        $exceptionCount = $this->drainBuffer(
            $exceptionBuffer,
            static fn (string $path): array => ExceptionPayloadService::merge($exceptionBuffer->readEntries($path)),
            $storeExceptions,
        );

        return new LocalTelemetryDrainData($runtimeCount, $exceptionCount);
    }

    /**
     * Reads and validates the same inputs for preflight, registration and draining.
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function loadConfiguration(Application $application, LocalTelemetryOptionsData $options): ExcubiaConfigurationData
    {
        $configuration = (new ExcubiaConfigurationLoader)->load($options->configPath, $application->basePath());

        foreach ($options->enabledTypes as $type) {
            if (! is_string($type) || RuntimeTypeEnum::tryFrom($type) === null) {
                throw new InvalidConfigurationException('Enabled types must be runtime wire type names.');
            }
        }

        foreach ($options->sampleRates as $type => $rate) {
            if (! is_string($type) || RuntimeTypeEnum::tryFrom($type) === null || (! is_int($rate) && ! is_float($rate)) || ! is_finite($rate) || $rate < 0 || $rate > 1) {
                throw new InvalidConfigurationException('Sample rates must be keyed by runtime wire type and be finite numbers between 0 and 1.');
            }
        }

        return $configuration;
    }

    /** @internal */
    private function runtimeConfiguration(RuntimeConfigurationData $runtime, LocalTelemetryOptionsData $options): RuntimeConfigurationData
    {
        $selection = [];

        foreach (RuntimeTypeEnum::cases() as $type) {
            $selection[$type->value] = in_array($type->value, $options->enabledTypes, true);
        }

        return new RuntimeConfigurationData(
            isEnabled: $runtime->isEnabled,
            enabledTypes: $selection,
            sampleRates: [...$options->sampleRates, ...$runtime->sampleRates],
            slowQueryThresholdMs: $runtime->slowQueryThresholdMs,
            bufferMaxBytes: $runtime->bufferMaxBytes,
            duplicateQueryThreshold: $runtime->duplicateQueryThreshold,
            ignoredCommands: $runtime->ignoredCommands,
            serverName: $runtime->serverName,
            isServerNameVariableInvalid: $runtime->isServerNameVariableInvalid,
            healthCheckIds: $runtime->healthCheckIds,
            healthCheckBudgetMs: $runtime->healthCheckBudgetMs,
            healthTotalBudgetMs: $runtime->healthTotalBudgetMs,
        );
    }

    /**
     * @param  Closure(string): list<array<string, mixed>>  $read
     * @param  Closure(string, list<array<string, mixed>>): bool  $store
     *
     * @internal
     */
    private function drainBuffer(RuntimeBufferService $buffer, Closure $read, Closure $store): int
    {
        $stored = 0;

        foreach ($buffer->claimBatches() as $batch) {
            $entries = $read($batch['path']);

            if ($entries !== [] && $store($batch['batchId'], $entries)) {
                $stored++;
            }

            $buffer->delete($batch['path']);
        }

        return $stored;
    }
}
