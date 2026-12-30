<?php

declare(strict_types=1);

namespace Qiick\Excubia\Configuration;

use Qiick\Excubia\Data\DependencyLicensesConfigurationData;
use Qiick\Excubia\Data\EnvExampleSyncConfigurationData;
use Qiick\Excubia\Data\ExceptionConfigurationData;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\RuntimeConfigurationData;
use Qiick\Excubia\Enums\RuntimeTypeEnum;
use Qiick\Excubia\Enums\SeverityEnum;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;

/**
 * Reads `excubia.json`. Unknown keys are a configuration error.
 *
 * A missing default file means the spec defaults. An explicit path that
 * does not exist is an error, because the caller asked for that file.
 * `advisoryId` is copied onto the ignore rule so the existing matcher can
 * target one advisory.
 *
 * The one environment variable read here is `EXCUBIA_SERVER_NAME` (#162),
 * which wins over `runtime.server.name`. An invalid value is not an error:
 * the server falls back to its hashed id and the push command warns.
 *
 * @internal
 */
final class ExcubiaConfigurationLoader
{
    /**
     * The heartbeat staleness default is two intervals, but never less: a short interval must not flag one slow run.
     *
     * @internal
     */
    private const MINIMUM_HEARTBEAT_STALE_MINUTES = 10;

    /**
     * @param  array<string, string>|null  $environment  tests pass variables here; null reads getenv()
     *
     * @internal
     */
    public function __construct(private readonly ?array $environment = null) {}

    /**
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    public function load(?string $configuredPath, string $projectRoot): ExcubiaConfigurationData
    {
        $path = $configuredPath ?? $projectRoot.DIRECTORY_SEPARATOR.'excubia.json';

        if ($configuredPath === null && ! is_file($path)) {
            return ExcubiaConfigurationData::defaults();
        }

        if (! is_file($path)) {
            throw new InvalidConfigurationException('Config file ['.$path.'] was not found.');
        }

        return $this->fromDocument($this->readObject($path), $projectRoot);
    }

    /**
     * @param  array<string, mixed>  $document
     *
     * @internal
     */
    private function fromDocument(array $document, string $projectRoot): ExcubiaConfigurationData
    {
        $this->rejectUnknownKeys($document, ['$schema', 'failOn', 'includeDev', 'checks', 'ignore', 'cache', 'app', 'strict', 'healthEndpoint', 'runtime', 'exceptions', 'privacy', 'release', 'schedule'], 'excubia.json');
        $defaults = ExcubiaConfigurationData::defaults();

        if (array_key_exists('$schema', $document) && ! is_string($document['$schema'])) {
            throw new InvalidConfigurationException('$schema must be a string.');
        }

        $schedule = $this->schedule($document['schedule'] ?? []);
        $checks = $this->checks($document['checks'] ?? [], $defaults, $schedule['heartbeatMinutes']);
        $cache = $this->cache($document['cache'] ?? [], $projectRoot);
        $app = $this->app($document['app'] ?? []);
        $healthEndpoint = $this->healthEndpoint($document['healthEndpoint'] ?? []);

        return new ExcubiaConfigurationData(
            failOnSeverity: array_key_exists('failOn', $document) ? $this->failOn($document['failOn']) : $defaults->failOnSeverity,
            isDevelopmentDependencyIncluded: array_key_exists('includeDev', $document) ? $this->boolean($document['includeDev'], 'includeDev') : $defaults->isDevelopmentDependencyIncluded,
            staleAfterMonths: $checks['staleAfterMonths'],
            phpWarnDaysBeforeEndOfLife: $checks['phpWarnDaysBeforeEndOfLife'],
            laravelWarnDaysBeforeEndOfLife: $checks['laravelWarnDaysBeforeEndOfLife'],
            isNodeEndOfLifeCheckEnabled: $checks['isNodeEndOfLifeCheckEnabled'],
            ignoreRules: $this->ignoreRules($document['ignore'] ?? []),
            cacheDirectory: $cache['directory'],
            cacheTtlHours: $cache['ttlHours'],
            appUrl: $app['url'],
            appToken: $app['token'],
            isStrict: array_key_exists('strict', $document) ? $this->boolean($document['strict'], 'strict') : $defaults->isStrict,
            isHealthEndpointEnabled: $healthEndpoint['enabled'],
            healthEndpointPath: $healthEndpoint['path'],
            schedulerHeartbeatStaleAfterMinutes: $checks['schedulerHeartbeatStaleAfterMinutes'],
            schedulerLateAfterMinutes: $checks['schedulerLateAfterMinutes'],
            failedJobHighSeverityAfterHours: $checks['failedJobHighSeverityAfterHours'],
            runtime: $this->runtime($document['runtime'] ?? []),
            exceptions: $this->exceptions($document['exceptions'] ?? []),
            skippedPackagePatterns: $this->skippedPackagePatterns($document['privacy'] ?? []),
            release: $this->release($document),
            dependencyLicenses: $this->dependencyLicenses($document['checks'] ?? []),
            databaseConnectionNames: $checks['databaseConnectionNames'],
            diskSpaceWarnAtPercentUsed: $checks['diskSpaceWarnAtPercentUsed'],
            diskSpaceFailAtPercentUsed: $checks['diskSpaceFailAtPercentUsed'],
            queueBacklogMaxOldestAgeMinutes: $checks['queueBacklogMaxOldestAgeMinutes'],
            queueBacklogMaxPendingJobs: $checks['queueBacklogMaxPendingJobs'],
            queueBacklogQueueNames: $checks['queueBacklogQueueNames'],
            envExampleSync: $this->envExampleSync($document['checks'] ?? []),
            queueWorkersStaleAfterMinutes: $checks['queueWorkersStaleAfterMinutes'],
            backupsMaxAgeHours: $checks['backupsMaxAgeHours'],
            databaseConnectionsWarnAt: $checks['databaseConnectionsWarnAt'],
            databaseConnectionsFailAt: $checks['databaseConnectionsFailAt'],
            databaseSizeWarnAtMb: $checks['databaseSizeWarnAtMb'],
            redisMemoryWarnAtPercentUsed: $checks['redisMemoryWarnAtPercentUsed'],
            redisMemoryFailAtPercentUsed: $checks['redisMemoryFailAtPercentUsed'],
            redisMemoryConnectionNames: $checks['redisMemoryConnectionNames'],
            heartbeatIntervalMinutes: $schedule['heartbeatMinutes'],
            pushRuntimeIntervalMinutes: $schedule['pushRuntimeMinutes'],
        );
    }

    /**
     * How often the Laravel provider schedules its own commands. The allowed
     * values are checked by the data object.
     *
     * @return array{heartbeatMinutes: int, pushRuntimeMinutes: int}
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function schedule(mixed $schedule): array
    {
        if (! is_array($schedule)) {
            throw new InvalidConfigurationException('schedule must be an object.');
        }

        $this->rejectUnknownKeys($schedule, ['heartbeatMinutes', 'pushRuntimeMinutes'], 'schedule');

        return [
            'heartbeatMinutes' => $this->integer($schedule['heartbeatMinutes'] ?? ExcubiaConfigurationData::DEFAULT_INTERVAL_MINUTES, 'schedule.heartbeatMinutes'),
            'pushRuntimeMinutes' => $this->integer($schedule['pushRuntimeMinutes'] ?? ExcubiaConfigurationData::DEFAULT_INTERVAL_MINUTES, 'schedule.pushRuntimeMinutes'),
        ];
    }

    /**
     * `checks.env-example-sync`: `ignoreKeys` (key names or globs, added to
     * the default list) and `useDefaultIgnoreKeys` (default true; false
     * makes `ignoreKeys` replace the defaults). The glob syntax is checked
     * by the data object.
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function envExampleSync(mixed $checks): EnvExampleSyncConfigurationData
    {
        $settings = is_array($checks) ? ($checks['env-example-sync'] ?? []) : [];

        if (! is_array($settings)) {
            throw new InvalidConfigurationException('checks.env-example-sync must be an object.');
        }

        $this->rejectUnknownKeys($settings, ['ignoreKeys', 'useDefaultIgnoreKeys'], 'checks.env-example-sync');

        return new EnvExampleSyncConfigurationData(
            ignoreKeys: $this->stringList($settings['ignoreKeys'] ?? [], 'checks.env-example-sync.ignoreKeys'),
            shouldUseDefaultIgnoreKeys: array_key_exists('useDefaultIgnoreKeys', $settings) ? $this->boolean($settings['useDefaultIgnoreKeys'], 'checks.env-example-sync.useDefaultIgnoreKeys') : true,
        );
    }

    /**
     * `checks.dependency-licenses`: `allowed` and `denied` license globs
     * and `includeDev` (default false; `--no-dev` and the top-level
     * `includeDev` still drop Composer dev packages from the snapshot).
     * The glob syntax is checked by the data object.
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function dependencyLicenses(mixed $checks): DependencyLicensesConfigurationData
    {
        $settings = is_array($checks) ? ($checks['dependency-licenses'] ?? []) : [];

        if (! is_array($settings)) {
            throw new InvalidConfigurationException('checks.dependency-licenses must be an object.');
        }

        $this->rejectUnknownKeys($settings, ['allowed', 'denied', 'includeDev'], 'checks.dependency-licenses');

        return new DependencyLicensesConfigurationData(
            allowedLicenses: $this->stringList($settings['allowed'] ?? [], 'checks.dependency-licenses.allowed'),
            deniedLicenses: $this->stringList($settings['denied'] ?? [], 'checks.dependency-licenses.denied'),
            isDevelopmentDependencyIncluded: array_key_exists('includeDev', $settings) ? $this->boolean($settings['includeDev'], 'checks.dependency-licenses.includeDev') : false,
        );
    }

    /**
     * The `release` key as written. Only its type is checked here: a string
     * outside the release syntax is reported as a null release by
     * `ReleaseService`, as for the environment variables.
     *
     * @param  array<string, mixed>  $document
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function release(array $document): ?string
    {
        if (! array_key_exists('release', $document)) {
            return null;
        }

        if (! is_string($document['release'])) {
            throw new InvalidConfigurationException('release must be a string.');
        }

        return $document['release'];
    }

    /**
     * `privacy.skipPackages`: package name globs never sent to a public data
     * source. The glob syntax is checked by `ExcubiaConfigurationData`.
     *
     * @return list<string>
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function skippedPackagePatterns(mixed $privacy): array
    {
        if (! is_array($privacy)) {
            throw new InvalidConfigurationException('privacy must be an object.');
        }

        $this->rejectUnknownKeys($privacy, ['skipPackages'], 'privacy');

        return $this->stringList($privacy['skipPackages'] ?? [], 'privacy.skipPackages');
    }

    /**
     * Opt-in exception capture (`docs/exception-schema.json`), independent of
     * `runtime`. The app URL and token are the shared `app` keys.
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function exceptions(mixed $exceptions): ExceptionConfigurationData
    {
        if (! is_array($exceptions)) {
            throw new InvalidConfigurationException('exceptions must be an object.');
        }

        $this->rejectUnknownKeys($exceptions, ['enabled', 'maskPatterns', 'ignore', 'bufferMaxBytes'], 'exceptions');

        return new ExceptionConfigurationData(
            isEnabled: array_key_exists('enabled', $exceptions) ? $this->boolean($exceptions['enabled'], 'exceptions.enabled') : false,
            maskPatterns: $this->stringList($exceptions['maskPatterns'] ?? [], 'exceptions.maskPatterns'),
            ignoredClasses: array_map(static fn (string $class): string => ltrim($class, '\\'), $this->stringList($exceptions['ignore'] ?? [], 'exceptions.ignore')),
            bufferMaxBytes: array_key_exists('bufferMaxBytes', $exceptions) ? $this->integer($exceptions['bufferMaxBytes'], 'exceptions.bufferMaxBytes') : ExceptionConfigurationData::DEFAULT_BUFFER_MAX_BYTES,
        );
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    private function stringList(mixed $value, string $label): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidConfigurationException($label.' must be a list of strings.');
        }

        foreach ($value as $index => $item) {
            $this->requiredString($item, $label.'['.$index.']');
        }

        /** @var list<string> $value */
        return $value;
    }

    /**
     * Opt-in runtime aggregates (`docs/runtime-schema.json`). The app URL and
     * token are the `app` keys shared with `excubia push`.
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function runtime(mixed $runtime): RuntimeConfigurationData
    {
        if (! is_array($runtime)) {
            throw new InvalidConfigurationException('runtime must be an object.');
        }

        $typeKeys = array_map(static fn (RuntimeTypeEnum $type): string => $type->configurationKey(), RuntimeTypeEnum::cases());
        $this->rejectUnknownKeys($runtime, ['enabled', 'bufferMaxBytes', ...$typeKeys], 'runtime');
        $enabledTypes = [];
        $sampleRates = [];
        $slowQueryThresholdMs = RuntimeConfigurationData::DEFAULT_SLOW_QUERY_THRESHOLD_MS;
        $duplicateQueryThreshold = RuntimeConfigurationData::DEFAULT_DUPLICATE_QUERY_THRESHOLD;
        $ignoredCommands = RuntimeConfigurationData::DEFAULT_IGNORED_COMMANDS;
        $serverName = null;
        $healthCheckIds = RuntimeConfigurationData::HEALTH_CHECK_IDS;
        $healthCheckBudgetMs = RuntimeConfigurationData::DEFAULT_HEALTH_CHECK_BUDGET_MS;
        $healthTotalBudgetMs = RuntimeConfigurationData::DEFAULT_HEALTH_TOTAL_BUDGET_MS;
        $extraKeys = [
            RuntimeTypeEnum::SlowQuery->value => ['thresholdMs'],
            RuntimeTypeEnum::DuplicateQuery->value => ['threshold'],
            RuntimeTypeEnum::Server->value => ['name'],
            RuntimeTypeEnum::Command->value => ['ignore'],
            RuntimeTypeEnum::Health->value => ['checks', 'checkBudgetMs', 'totalBudgetMs'],
        ];

        foreach (RuntimeTypeEnum::cases() as $type) {
            $label = 'runtime.'.$type->configurationKey();
            $settings = $runtime[$type->configurationKey()] ?? [];

            if (! is_array($settings)) {
                throw new InvalidConfigurationException($label.' must be an object.');
            }

            $this->rejectUnknownKeys($settings, ['enabled', 'sampleRate', ...$extraKeys[$type->value] ?? []], $label);

            if (array_key_exists('enabled', $settings)) {
                $enabledTypes[$type->value] = $this->boolean($settings['enabled'], $label.'.enabled');
            }

            if (array_key_exists('sampleRate', $settings)) {
                if (! is_int($settings['sampleRate']) && ! is_float($settings['sampleRate'])) {
                    throw new InvalidConfigurationException($label.'.sampleRate must be a number between 0 and 1.');
                }

                $sampleRates[$type->value] = (float) $settings['sampleRate'];
            }

            if (array_key_exists('thresholdMs', $settings)) {
                $slowQueryThresholdMs = $this->integer($settings['thresholdMs'], $label.'.thresholdMs');
            }

            if (array_key_exists('threshold', $settings)) {
                $duplicateQueryThreshold = $this->integer($settings['threshold'], $label.'.threshold');
            }

            if (array_key_exists('ignore', $settings)) {
                $ignoredCommands = $this->stringList($settings['ignore'], $label.'.ignore');
            }

            if (array_key_exists('checks', $settings)) {
                $healthCheckIds = $this->stringList($settings['checks'], $label.'.checks');
            }

            if (array_key_exists('checkBudgetMs', $settings)) {
                $healthCheckBudgetMs = $this->integer($settings['checkBudgetMs'], $label.'.checkBudgetMs');
            }

            if (array_key_exists('totalBudgetMs', $settings)) {
                $healthTotalBudgetMs = $this->integer($settings['totalBudgetMs'], $label.'.totalBudgetMs');
            }

            if (array_key_exists('name', $settings)) {
                if (! is_string($settings['name'])) {
                    throw new InvalidConfigurationException($label.'.name must be a string.');
                }

                $serverName = $settings['name'];
            }
        }

        $serverNameVariable = $this->environmentValue(RuntimeConfigurationData::SERVER_NAME_VARIABLE);
        $isServerNameVariableInvalid = $serverNameVariable !== null && preg_match(RuntimeConfigurationData::SERVER_NAME_PATTERN, $serverNameVariable) !== 1;

        if ($serverNameVariable !== null) {
            $serverName = $isServerNameVariableInvalid ? null : $serverNameVariable;
        }

        return new RuntimeConfigurationData(
            isEnabled: array_key_exists('enabled', $runtime) ? $this->boolean($runtime['enabled'], 'runtime.enabled') : false,
            enabledTypes: $enabledTypes,
            sampleRates: $sampleRates,
            slowQueryThresholdMs: $slowQueryThresholdMs,
            bufferMaxBytes: array_key_exists('bufferMaxBytes', $runtime) ? $this->integer($runtime['bufferMaxBytes'], 'runtime.bufferMaxBytes') : RuntimeConfigurationData::DEFAULT_BUFFER_MAX_BYTES,
            duplicateQueryThreshold: $duplicateQueryThreshold,
            ignoredCommands: $ignoredCommands,
            serverName: $serverName,
            isServerNameVariableInvalid: $isServerNameVariableInvalid,
            healthCheckIds: $healthCheckIds,
            healthCheckBudgetMs: $healthCheckBudgetMs,
            healthTotalBudgetMs: $healthTotalBudgetMs,
        );
    }

    /**
     * A non-empty environment variable, else null.
     *
     * @internal
     */
    private function environmentValue(string $name): ?string
    {
        $value = $this->environment !== null ? ($this->environment[$name] ?? null) : getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Oh Dear-compatible health endpoint of the Laravel provider. The secret
     * is not a key here: it comes from `EXCUBIA_HEALTH_SECRET` only, so it is
     * never committed with the file.
     *
     * @return array{enabled: bool, path: string}
     *
     * @internal
     */
    private function healthEndpoint(mixed $healthEndpoint): array
    {
        if (! is_array($healthEndpoint)) {
            throw new InvalidConfigurationException('healthEndpoint must be an object.');
        }

        $this->rejectUnknownKeys($healthEndpoint, ['enabled', 'path'], 'healthEndpoint');

        return [
            'enabled' => array_key_exists('enabled', $healthEndpoint) ? $this->boolean($healthEndpoint['enabled'], 'healthEndpoint.enabled') : false,
            'path' => array_key_exists('path', $healthEndpoint)
                ? trim($this->requiredString($healthEndpoint['path'], 'healthEndpoint.path'), '/')
                : ExcubiaConfigurationData::DEFAULT_HEALTH_ENDPOINT_PATH,
        ];
    }

    /**
     * `excubia push` target. Both keys are optional here; the push command
     * reports what is missing after the environment variables are applied.
     *
     * @return array{url: string|null, token: string|null}
     *
     * @internal
     */
    private function app(mixed $app): array
    {
        if (! is_array($app)) {
            throw new InvalidConfigurationException('app must be an object.');
        }

        $this->rejectUnknownKeys($app, ['url', 'token'], 'app');

        return [
            'url' => array_key_exists('url', $app) ? $this->requiredString($app['url'], 'app.url') : null,
            'token' => array_key_exists('token', $app) ? $this->requiredString($app['token'], 'app.token') : null,
        ];
    }

    /**
     * @return array{
     *     staleAfterMonths: int,
     *     phpWarnDaysBeforeEndOfLife: int,
     *     laravelWarnDaysBeforeEndOfLife: int,
     *     isNodeEndOfLifeCheckEnabled: bool,
     *     schedulerHeartbeatStaleAfterMinutes: int,
     *     schedulerLateAfterMinutes: int,
     *     failedJobHighSeverityAfterHours: int,
     *     databaseConnectionNames: list<string>,
     *     diskSpaceWarnAtPercentUsed: int,
     *     diskSpaceFailAtPercentUsed: int,
     *     queueBacklogMaxOldestAgeMinutes: int,
     *     queueBacklogMaxPendingJobs: int,
     *     queueBacklogQueueNames: list<string>,
     *     queueWorkersStaleAfterMinutes: int,
     *     backupsMaxAgeHours: int,
     *     databaseConnectionsWarnAt: int,
     *     databaseConnectionsFailAt: int,
     *     databaseSizeWarnAtMb: int|null,
     *     redisMemoryWarnAtPercentUsed: int,
     *     redisMemoryFailAtPercentUsed: int,
     *     redisMemoryConnectionNames: list<string>
     * }
     *
     * @internal
     */
    private function checks(mixed $checks, ExcubiaConfigurationData $defaults, int $heartbeatIntervalMinutes): array
    {
        if (! is_array($checks)) {
            throw new InvalidConfigurationException('checks must be an object.');
        }

        $this->rejectUnknownKeys($checks, ['composer-stale', 'php-eol', 'laravel-eol', 'node-eol', 'laravel-scheduler-heartbeat', 'laravel-failed-jobs', 'dependency-licenses', 'laravel-database', 'laravel-disk-space', 'laravel-queue-backlog', 'env-example-sync', 'laravel-queue-workers', 'laravel-backups', 'laravel-database-connections', 'laravel-database-size', 'laravel-redis-memory'], 'checks');
        $schedulerHeartbeat = $this->checkObject($checks, 'laravel-scheduler-heartbeat', ['staleAfterMinutes', 'lateAfterMinutes']);
        $database = $this->checkObject($checks, 'laravel-database', ['connections']);
        $diskSpace = $this->checkObject($checks, 'laravel-disk-space', ['warnAtPercentUsed', 'failAtPercentUsed']);
        $queueBacklog = $this->checkObject($checks, 'laravel-queue-backlog', ['maxOldestAgeMinutes', 'maxPendingJobs', 'queues']);
        $databaseConnections = $this->checkObject($checks, 'laravel-database-connections', ['warnAt', 'failAt']);
        $databaseSize = $this->checkObject($checks, 'laravel-database-size', ['warnAtMb']);
        $redisMemory = $this->checkObject($checks, 'laravel-redis-memory', ['warnAtPercentUsed', 'failAtPercentUsed', 'connections']);

        return [
            'staleAfterMonths' => $this->integerSetting($checks, 'composer-stale', 'staleAfterMonths', $defaults->staleAfterMonths),
            'phpWarnDaysBeforeEndOfLife' => $this->integerSetting($checks, 'php-eol', 'warnDaysBeforeEol', $defaults->phpWarnDaysBeforeEndOfLife),
            'laravelWarnDaysBeforeEndOfLife' => $this->integerSetting($checks, 'laravel-eol', 'warnDaysBeforeEol', $defaults->laravelWarnDaysBeforeEndOfLife),
            'isNodeEndOfLifeCheckEnabled' => $this->booleanSetting($checks, 'node-eol', 'enabled', $defaults->isNodeEndOfLifeCheckEnabled),
            'schedulerHeartbeatStaleAfterMinutes' => array_key_exists('staleAfterMinutes', $schedulerHeartbeat) ? $this->integer($schedulerHeartbeat['staleAfterMinutes'], 'checks.laravel-scheduler-heartbeat.staleAfterMinutes') : max(self::MINIMUM_HEARTBEAT_STALE_MINUTES, 2 * $heartbeatIntervalMinutes),
            'schedulerLateAfterMinutes' => array_key_exists('lateAfterMinutes', $schedulerHeartbeat) ? $this->integer($schedulerHeartbeat['lateAfterMinutes'], 'checks.laravel-scheduler-heartbeat.lateAfterMinutes') : $defaults->schedulerLateAfterMinutes,
            'failedJobHighSeverityAfterHours' => $this->integerSetting($checks, 'laravel-failed-jobs', 'highSeverityAfterHours', $defaults->failedJobHighSeverityAfterHours),
            'databaseConnectionNames' => $this->stringList($database['connections'] ?? [], 'checks.laravel-database.connections'),
            'diskSpaceWarnAtPercentUsed' => array_key_exists('warnAtPercentUsed', $diskSpace) ? $this->integer($diskSpace['warnAtPercentUsed'], 'checks.laravel-disk-space.warnAtPercentUsed') : $defaults->diskSpaceWarnAtPercentUsed,
            'diskSpaceFailAtPercentUsed' => array_key_exists('failAtPercentUsed', $diskSpace) ? $this->integer($diskSpace['failAtPercentUsed'], 'checks.laravel-disk-space.failAtPercentUsed') : $defaults->diskSpaceFailAtPercentUsed,
            'queueBacklogMaxOldestAgeMinutes' => array_key_exists('maxOldestAgeMinutes', $queueBacklog) ? $this->integer($queueBacklog['maxOldestAgeMinutes'], 'checks.laravel-queue-backlog.maxOldestAgeMinutes') : $defaults->queueBacklogMaxOldestAgeMinutes,
            'queueBacklogMaxPendingJobs' => array_key_exists('maxPendingJobs', $queueBacklog) ? $this->integer($queueBacklog['maxPendingJobs'], 'checks.laravel-queue-backlog.maxPendingJobs') : $defaults->queueBacklogMaxPendingJobs,
            'queueBacklogQueueNames' => $this->stringList($queueBacklog['queues'] ?? [], 'checks.laravel-queue-backlog.queues'),
            'queueWorkersStaleAfterMinutes' => $this->integerSetting($checks, 'laravel-queue-workers', 'staleAfterMinutes', $defaults->queueWorkersStaleAfterMinutes),
            'backupsMaxAgeHours' => $this->integerSetting($checks, 'laravel-backups', 'maxAgeHours', $defaults->backupsMaxAgeHours),
            'databaseConnectionsWarnAt' => array_key_exists('warnAt', $databaseConnections) ? $this->integer($databaseConnections['warnAt'], 'checks.laravel-database-connections.warnAt') : $defaults->databaseConnectionsWarnAt,
            'databaseConnectionsFailAt' => array_key_exists('failAt', $databaseConnections) ? $this->integer($databaseConnections['failAt'], 'checks.laravel-database-connections.failAt') : $defaults->databaseConnectionsFailAt,
            'databaseSizeWarnAtMb' => array_key_exists('warnAtMb', $databaseSize) ? $this->integer($databaseSize['warnAtMb'], 'checks.laravel-database-size.warnAtMb') : $defaults->databaseSizeWarnAtMb,
            'redisMemoryWarnAtPercentUsed' => array_key_exists('warnAtPercentUsed', $redisMemory) ? $this->integer($redisMemory['warnAtPercentUsed'], 'checks.laravel-redis-memory.warnAtPercentUsed') : $defaults->redisMemoryWarnAtPercentUsed,
            'redisMemoryFailAtPercentUsed' => array_key_exists('failAtPercentUsed', $redisMemory) ? $this->integer($redisMemory['failAtPercentUsed'], 'checks.laravel-redis-memory.failAtPercentUsed') : $defaults->redisMemoryFailAtPercentUsed,
            'redisMemoryConnectionNames' => $this->stringList($redisMemory['connections'] ?? [], 'checks.laravel-redis-memory.connections'),
        ];
    }

    /**
     * The settings object of one check, empty when absent; keys outside
     * `$allowedKeys` are a configuration error.
     *
     * @param  array<mixed>  $checks
     * @param  list<string>  $allowedKeys
     * @return array<mixed>
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    private function checkObject(array $checks, string $checkId, array $allowedKeys): array
    {
        $check = $checks[$checkId] ?? [];

        if (! is_array($check)) {
            throw new InvalidConfigurationException('checks.'.$checkId.' must be an object.');
        }

        $this->rejectUnknownKeys($check, $allowedKeys, 'checks.'.$checkId);

        return $check;
    }

    /**
     * @param  array<mixed>  $checks
     *
     * @internal
     */
    private function integerSetting(array $checks, string $checkId, string $key, int $default): int
    {
        if (! array_key_exists($checkId, $checks)) {
            return $default;
        }

        $check = $checks[$checkId];

        if (! is_array($check)) {
            throw new InvalidConfigurationException('checks.'.$checkId.' must be an object.');
        }

        $this->rejectUnknownKeys($check, [$key], 'checks.'.$checkId);

        if (! array_key_exists($key, $check)) {
            return $default;
        }

        return $this->integer($check[$key], 'checks.'.$checkId.'.'.$key);
    }

    /**
     * @param  array<mixed>  $checks
     *
     * @internal
     */
    private function booleanSetting(array $checks, string $checkId, string $key, bool $defaultValue): bool
    {
        if (! array_key_exists($checkId, $checks)) {
            return $defaultValue;
        }

        $check = $checks[$checkId];

        if (! is_array($check)) {
            throw new InvalidConfigurationException('checks.'.$checkId.' must be an object.');
        }

        $this->rejectUnknownKeys($check, [$key], 'checks.'.$checkId);

        if (! array_key_exists($key, $check)) {
            return $defaultValue;
        }

        return $this->boolean($check[$key], 'checks.'.$checkId.'.'.$key);
    }

    /**
     * @return array{directory: string|null, ttlHours: int}
     *
     * @internal
     */
    private function cache(mixed $cache, string $projectRoot): array
    {
        $defaults = ExcubiaConfigurationData::defaults();

        if (! is_array($cache)) {
            throw new InvalidConfigurationException('cache must be an object.');
        }

        $this->rejectUnknownKeys($cache, ['directory', 'ttlHours'], 'cache');

        $directory = $defaults->cacheDirectory;

        if (array_key_exists('directory', $cache)) {
            if ($cache['directory'] !== null && ! is_string($cache['directory'])) {
                throw new InvalidConfigurationException('cache.directory must be a string or null.');
            }

            $directory = $this->resolvedCacheDirectory($cache['directory'], $projectRoot);
        }

        return [
            'directory' => $directory,
            'ttlHours' => array_key_exists('ttlHours', $cache) ? $this->integer($cache['ttlHours'], 'cache.ttlHours') : $defaults->cacheTtlHours,
        ];
    }

    /**
     * A relative `cache.directory` is resolved against the project root and
     * must stay inside it, including through every existing parent, so a
     * scanned project cannot make Excubia write cache files at an arbitrary
     * path or follow a symlink out of the project.
     *
     * @internal
     */
    private function resolvedCacheDirectory(?string $directory, string $projectRoot): ?string
    {
        if ($directory === null) {
            return null;
        }

        if ($directory === '') {
            throw new InvalidConfigurationException('cache.directory must be a string or null.');
        }

        $root = realpath($projectRoot);
        $root = rtrim(str_replace('\\', '/', $root === false ? $projectRoot : $root), '/');
        $isAbsolute = str_starts_with($directory, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $directory) === 1;
        $combined = $isAbsolute ? $directory : $root.'/'.$directory;
        $normalized = $this->normalizedPath($combined);

        if ($normalized !== $root && ! str_starts_with($normalized, $root.'/')) {
            throw new InvalidConfigurationException('cache.directory must stay inside the project.');
        }

        $existing = $normalized;

        while ($existing !== $root && $existing !== '/' && $existing !== '' && ! file_exists($existing) && ! is_link($existing)) {
            $parent = dirname($existing);

            if ($parent === $existing) {
                break;
            }

            $existing = $parent;
        }

        $resolvedExisting = realpath($existing);

        if ($resolvedExisting === false) {
            throw new InvalidConfigurationException('cache.directory must stay inside the project.');
        }

        $resolvedExisting = rtrim(str_replace('\\', '/', $resolvedExisting), '/');

        if ($resolvedExisting !== $root && ! str_starts_with($resolvedExisting, $root.'/')) {
            throw new InvalidConfigurationException('cache.directory must stay inside the project.');
        }

        if (file_exists($normalized) || is_link($normalized)) {
            return $resolvedExisting;
        }

        $suffix = substr($normalized, strlen(rtrim(str_replace('\\', '/', $existing), '/')));

        return $resolvedExisting.$suffix;
    }

    /** @internal */
    private function normalizedPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $isAbsolute = str_starts_with($path, '/');
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return ($isAbsolute ? '/' : '').implode('/', $parts);
    }

    /**
     * @return list<array{checkId: string, subject: string, advisoryId: string|null, reason: string, until: string|null}>
     *
     * @internal
     */
    private function ignoreRules(mixed $ignore): array
    {
        if (! is_array($ignore) || ! array_is_list($ignore)) {
            throw new InvalidConfigurationException('ignore must be a list.');
        }

        $rules = [];

        foreach ($ignore as $index => $rule) {
            if (! is_array($rule)) {
                throw new InvalidConfigurationException('ignore['.$index.'] must be an object.');
            }

            $this->rejectUnknownKeys($rule, ['checkId', 'subject', 'advisoryId', 'reason', 'until'], 'ignore['.$index.']');

            $advisoryId = $rule['advisoryId'] ?? null;

            if ($advisoryId !== null && ! is_string($advisoryId)) {
                throw new InvalidConfigurationException('ignore['.$index.'].advisoryId must be a string or null.');
            }

            $until = $rule['until'] ?? null;

            if ($until !== null && ! is_string($until)) {
                throw new InvalidConfigurationException('ignore['.$index.'].until must be a Y-m-d date or null.');
            }

            $rules[] = [
                'checkId' => $this->requiredString($rule['checkId'] ?? null, 'ignore['.$index.'].checkId'),
                'subject' => $this->requiredString($rule['subject'] ?? null, 'ignore['.$index.'].subject'),
                'advisoryId' => $advisoryId,
                'reason' => $this->requiredString($rule['reason'] ?? null, 'ignore['.$index.'].reason'),
                'until' => $until,
            ];
        }

        return $rules;
    }

    /** @internal */
    private function failOn(mixed $value): ?SeverityEnum
    {
        if ($value === 'none') {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidConfigurationException('failOn must be critical, high, medium, low, or none.');
        }

        $severity = SeverityEnum::tryFrom($value);

        if ($severity === null) {
            throw new InvalidConfigurationException('failOn must be critical, high, medium, low, or none.');
        }

        return $severity;
    }

    /** @internal */
    private function boolean(mixed $value, string $label): bool
    {
        if (! is_bool($value)) {
            throw new InvalidConfigurationException($label.' must be a boolean.');
        }

        return $value;
    }

    /** @internal */
    private function integer(mixed $value, string $label): int
    {
        if (! is_int($value)) {
            throw new InvalidConfigurationException($label.' must be an integer.');
        }

        return $value;
    }

    /** @internal */
    private function requiredString(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidConfigurationException($label.' must be a non-empty string.');
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $document
     * @param  list<string>  $allowedKeys
     *
     * @internal
     */
    private function rejectUnknownKeys(array $document, array $allowedKeys, string $label): void
    {
        foreach ($document as $key => $value) {
            if (! is_string($key) || ! in_array($key, $allowedKeys, true)) {
                throw new InvalidConfigurationException('Unknown '.$label.' key ['.$key.'].');
            }
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    private function readObject(string $path): array
    {
        $size = filesize($path);

        if ($size === false) {
            throw new InvalidConfigurationException('Config file ['.$path.'] could not be read.');
        }

        if ($size > 50 * 1024 * 1024) {
            throw new InvalidConfigurationException('Config file ['.$path.'] is larger than 52428800 bytes.');
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new InvalidConfigurationException('Config file ['.$path.'] could not be read.');
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidConfigurationException('Config file ['.$path.'] is not valid JSON.', previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidConfigurationException('Config file ['.$path.'] must be a JSON object.');
        }

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidConfigurationException('Config file ['.$path.'] must be a JSON object.');
            }
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
