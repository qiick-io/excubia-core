# Public Laravel API

These methods accept a booted Laravel application. They follow the [versioning policy](./VERSIONING.md), and the [contract snapshot](../tests/Fixtures/Contracts/public-contracts.json) records their PHP signatures.

## Local reports

`Qiick\Excubia\Laravel\LaravelReportService::report($application, $configPath = null, $at = null)` scans the application's base path, including live Laravel posture with the standard probe defaults. Omit the config path to load the application's `excubia.json` or use the package defaults. An explicit path must point to an existing file.

The readonly `Qiick\Excubia\Data\LaravelReportData::$payload` contains the [report schema](./report-schema.json) as an associative array. Pass it to local report storage. The scan can consult public data sources and update its response cache. Test the timestamp with a supplied `DateTimeImmutable`, and the remote responses with a Symfony `MockHttpClient` passed to the service constructor. Use a temporary cache directory for test isolation.

`Qiick\Excubia\Exceptions\InvalidConfigurationException` and `Qiick\Excubia\Exceptions\LockfileNotFoundException` are available for callers to catch.

## Local telemetry

`Qiick\Excubia\Laravel\LocalTelemetryService` exposes three methods.

- `runtimeTypes()` lists readonly `Qiick\Excubia\Data\RuntimeTypeData` entries. Use `value` for aggregate and selection IDs, and `configurationKey` for names under `runtime` in the config file. Match types by value because newer releases can add entries.
- `register($application, $configPath, $enabledTypes, $sampleRates = [])` installs the configured runtime and exception collectors. Call once at boot, with the application's self-monitoring switch on. The file opts in to runtime and exception capture independently. Pass a list of supported wire values, such as `['request', 'notification']`. An omitted type is off. Sample rates are keyed by wire value, from zero to one. Rates in the file override the supplied fallback rates.
- `drain($application, $configPath, $enabledTypes, $sampleRates, $storeRuntime, $storeExceptions, $shouldSample = true, $at = null)` optionally samples enabled host and local health checks before delivering pending data. Existing batches are delivered even with sampling or collection off. The readonly `Qiick\Excubia\Data\LocalTelemetryDrainData` result has `runtime` and `exceptions` counts of newly stored batches. Use the same configuration, type selection and sample rates at boot and drain time. Pass `$shouldSample = false` for a drain while the product's self-monitoring switch is off.

Each storage callback receives the stable batch ID followed by the entries in the [runtime](./runtime-schema.json) or [exception](./exception-schema.json) payload. Keep storage idempotent by batch ID. Return `true` after a successful insert and `false` for a batch already handled. Both acknowledge the batch. Throw on a failed write to keep that batch and later batches for retry. The callback's exception propagates to the caller. Runtime batches are delivered before exception batches, with each buffer drained oldest first. Run one drain for a given local buffer at a time or make concurrent handling idempotent by batch ID.

Invalid configuration, invalid type or sample-rate overrides, and buffer errors can raise `InvalidConfigurationException`. Pass a `DateTimeImmutable` to `drain()` for deterministic sample times.

## Existing integration and fixture contracts

- Read the scheduler heartbeat from `excubia:scheduler-heartbeat` in the Laravel app's default cache store. Its Unix timestamp and missing-value handling are defined in the [heartbeat contract](./CONTRACTS.md#scheduled-entries-and-heartbeat-keys).
- Run the existing configuration check in isolation with `vendor/bin/excubia check --only=env-example-sync --offline --format=json --no-banner`. Inspect the findings in the report payload.
- Build finding lifecycle fixtures from the [report schema](./report-schema.json), including a known fingerprint. Exercise ingestion with the published runtime and exception payloads. For collector integration, dispatch Laravel events or report a controlled exception, then capture the payload from the `drain()` callbacks. Use `runtimeTypes()` to exercise product type selection.
