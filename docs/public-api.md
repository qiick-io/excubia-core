# Public Laravel API

These methods accept a booted Laravel application. They follow the [versioning policy](./VERSIONING.md), and the [contract snapshot](../tests/Fixtures/Contracts/public-contracts.json) records their PHP signatures.

## Local reports

`Qiick\Excubia\Laravel\LaravelReportService::report($application, $configPath = null, $at = null)` scans the application's base path and probes live Laravel posture using the configured database and Redis connections and queue names. Omit the config path to load the application's `excubia.json` or use the package defaults. An explicit path must point to an existing file.

The readonly `Qiick\Excubia\Data\LaravelReportData::$payload` contains the [report schema](./report-schema.json) as an associative array. Pass it to local report storage. The scan can consult public data sources and update its response cache. Test the timestamp with a supplied `DateTimeImmutable`, and the remote responses with a Symfony `MockHttpClient` passed to the service constructor. Use a temporary cache directory for test isolation.

Callers can catch `Qiick\Excubia\Exceptions\InvalidConfigurationException` and `Qiick\Excubia\Exceptions\LockfileNotFoundException`. Their constructors are internal.

## Local telemetry

`Qiick\Excubia\Laravel\LocalTelemetryService` uses one readonly `Qiick\Excubia\Data\LocalTelemetryOptionsData($configPath, $enabledTypes, $sampleRates = [])` for validation, registration and draining. Pass a list of supported wire values, such as `['request', 'notification']`. An omitted type is off. Sample rates are keyed by wire value, from zero to one. Rates in the file override the supplied fallback rates.

Use a separate configuration file for local delivery and keep runtime and exception capture off in the application's default `excubia.json`. Enabling either there makes the service provider schedule `excubia:push-runtime`, which would drain the same buffers over HTTP.

- `runtimeTypes()` lists readonly `Qiick\Excubia\Data\RuntimeTypeData` entries. Use `value` for aggregate and selection IDs, and `configurationKey` for names under `runtime` in the config file. Match types by value because newer releases can add entries.
- `validateOptions($application, $options): void` reads and validates the configuration file and the runtime type and sample-rate overrides. It throws `InvalidConfigurationException` for invalid input. Validation leaves collectors and buffers untouched.
- `register($application, $options)` installs the runtime and exception collectors at boot when the application's self-monitoring switch is on. The file opts in to each collector independently. Registration keeps any collector already installed on that application.
- `drain($application, $options, $storeRuntime, $storeExceptions, $shouldSample = true, $at = null)` optionally samples enabled host and local health checks before delivering pending data. Existing batches are delivered even with sampling or collection off. The readonly `Qiick\Excubia\Data\LocalTelemetryDrainData` result has `runtime` and `exceptions` counts of newly stored batches. Pass `$shouldSample = false` for a drain while the product's self-monitoring switch is off.

Each storage callback receives the stable batch ID followed by the entries in the [runtime](./runtime-schema.json) or [exception](./exception-schema.json) payload. Keep storage idempotent by batch ID. Return `true` after a successful insert and `false` for a batch already handled. Both acknowledge the batch. Throw on a failed write to keep that batch and later batches for retry. The callback's exception propagates to the caller. Runtime batches are delivered before exception batches, with each buffer drained oldest first. Run one drain for a given local buffer at a time or make concurrent handling idempotent by batch ID.

To handle invalid options separately, catch `InvalidConfigurationException` around `validateOptions()` and call `drain()` outside that catch. Each drain reads and validates the current options again. Buffer failures can raise the same exception, and should reach the caller's retry handling. Pass a `DateTimeImmutable` to `drain()` for deterministic sample times.

## Host sampling contracts

Bind a test implementation with Laravel's `$application->instance(Contract::class, $fake)` before calling `drain()` with sampling enabled. The sampler reads these bindings from the application it receives. Without a binding it uses the host readers.

- `Qiick\Excubia\Contracts\DiskSpaceContract` supplies disk usage for `server` samples and the used percentage for the `laravel-disk-space` runtime health check.
- `Qiick\Excubia\Contracts\ServerResourcesContract` supplies load averages, logical CPU cores, memory and container limits for `server` samples.

See the [host sampling signatures and return values](./CONTRACTS.md#laravel-host-sampling).

## Existing integration and fixture contracts

- Read the scheduler heartbeat using `Qiick\Excubia\Laravel\ExcubiaHeartbeatCommand::CACHE_KEY` (`excubia:scheduler-heartbeat`) in the Laravel app's default cache store. Its Unix timestamp and missing-value handling are defined in the [heartbeat contract](./CONTRACTS.md#scheduled-entries-and-heartbeat-keys).
- Run the existing configuration check in isolation with `vendor/bin/excubia check --only=env-example-sync --offline --format=json --no-banner`. Inspect the findings in the report payload.
- Build finding lifecycle fixtures from the [report schema](./report-schema.json), including a known fingerprint. Exercise ingestion with the published runtime and exception payloads. For collector integration, dispatch Laravel events or report a controlled exception, then capture the payload from the `drain()` callbacks. Use `runtimeTypes()` to exercise product type selection.
