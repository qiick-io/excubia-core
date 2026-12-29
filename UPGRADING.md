# Upgrading Excubia

See the [general 1.0 upgrade guide](docs/guides/upgrading.md) when moving from 0.x. The [changelog](CHANGELOG.md) records changes in earlier pre-releases.

## Masking and parsing hardening after 1.0.0-rc.6

`cache.directory` in `excubia.json` must resolve inside the scanned project, including through existing parent directories. A relative path is taken from the project root. Point CI caches at a directory inside the checkout and leave those files untracked: a cache file listed in the git index, or a symlink at a cache file path, is ignored and never overwritten. Cache entries whose `storedAt` is in the future are ignored and fetched again. Project files larger than 50 MiB, YAML nested deeper than 64 levels, and HTTP bodies larger than 8 MiB after decoding are refused. Runtime cache aggregates keep only the first segment of a key, split on `:`, `.`, `_`, `-` and `/` (`laravel_sessions` is now `laravel`). SQL masking follows the quote and backslash rules of the connection driver and its configured MySQL `modes` (`ANSI_QUOTES`, `NO_BACKSLASH_ESCAPES`); when the driver or its modes are not known, a string containing `\'` and the rest of the statement after it are masked as one `?`. On MySQL and MariaDB without `ANSI_QUOTES` in `modes`, double-quoted strings in slow-query and duplicate-query SQL are now masked.

## PHP integration after 1.0.0-rc.6

Use the [public Laravel API](docs/public-api.md) for in-process reporting, local telemetry, and host sampling. PHP declarations marked `@internal` can change in any release. Applications that read the scheduler heartbeat can continue to use `ExcubiaHeartbeatCommand::CACHE_KEY` with the default cache store.

## 1.0.0-rc.5 to 1.0.0-rc.6

With the package already constrained to `^1.0@rc`, run `composer update qiick/excubia-core`. This upgrade requires no database migration or configuration changes. CLI and Artisan commands and report, push, runtime and exception payloads keep their existing formats.

Laravel apps using local delivery can call `LocalTelemetryService::validateOptions($application, $options)` before `drain()` to handle invalid configuration separately. Catch `InvalidConfigurationException` around validation and let failures from `drain()` reach the caller’s retry handling. The preflight leaves collectors and buffers untouched. `drain()` still validates the current options on every call, so existing calls can continue as before.

For deterministic host readings, bind implementations of `Qiick\Excubia\Contracts\DiskSpaceContract` and `Qiick\Excubia\Contracts\ServerResourcesContract` in the same Laravel application container passed to `drain()`. Existing implementations keep their signatures. See the [host sampling contracts](docs/CONTRACTS.md#laravel-host-sampling).

## 1.0.0-rc.4 to 1.0.0-rc.5

With the package already constrained to `^1.0@rc`, run `composer update qiick/excubia-core`. Keep it in `require` if the deployed application runs it. This upgrade requires no database migration or configuration changes for existing CLI, Artisan or HTTP push users.

Laravel apps that call Excubia directly can replace internal report calls with `LaravelReportService::report()` and internal telemetry calls with `LocalTelemetryService::runtimeTypes()`, `register()` and `drain()`. Register at application boot and pass the same `LocalTelemetryOptionsData` to registration and draining. For local delivery, use a separate config file and leave runtime and exception capture disabled in the default `excubia.json` so the scheduled HTTP push does not drain the same buffers.

Store each batch idempotently by its batch ID. Return `true` for a new write or `false` for a batch already stored, and throw if the write fails so the batch remains available for retry. The [public Laravel API guide](docs/public-api.md) documents the signatures and callback contract.

## 1.0.0-rc.3 to 1.0.0-rc.4

With the package already constrained to `^1.0@rc`, run `composer update qiick/excubia-core`. Keep it in `require` if the deployed application runs it. This upgrade requires no database migration.

### Push endpoints (#336)

Reports, runtime batches and exception batches go to `/api/v1/reports`, `/api/v1/runtime` and `/api/v1/exceptions`. Keep `EXCUBIA_APP_URL` or `app.url` set to the app's base URL. Add the three versioned paths to any firewall, WAF or proxy allowlist before upgrading.

An HTTP `404` on a versioned path triggers one attempt at the corresponding legacy path, using the same envelope and `batchId`. The legacy attempt has no HTTP retries. The payloads and protocol version stay at version 1. excubia-app keeps the legacy paths as deprecated aliases until 2.0, when Excubia also drops the fallback.

### Heartbeat, push cadence and buffers (#335)

- The provider schedules `excubia:heartbeat` by default. It now runs every 15 minutes, as does `excubia:push-runtime` when runtime monitoring or exception capture is enabled. Keep Laravel's scheduler running every minute so it can also dispatch other tasks on time. Verify the entries with `php artisan schedule:list`.
- `server` and `health` are sampled per push, so samples arrive every 15 minutes by default. Buffered events can wait up to one push interval before delivery in normal operation. If your excubia-app version treats a server as silent after five minutes, upgrade it first or retain the one-minute push interval until it supports `EXCUBIA_PUSH_INTERVAL_MINUTES`. Set that variable on excubia-app to at least the longest configured push interval across its projects.
- To keep both commands on the previous cadence, add `"schedule": { "heartbeatMinutes": 1, "pushRuntimeMinutes": 1 }` to `excubia.json` after updating the package. Both values accept divisors of 60 from 1 to 30. Remove the `schedule` key before rolling back to rc.3.
- Unless explicitly configured, the heartbeat check now warns after two heartbeat intervals, with a minimum of 10 minutes (30 minutes by default). The runtime and exception buffers now default to 8 MiB each, up from 1 MiB. Explicit values for `checks.laravel-scheduler-heartbeat.staleAfterMinutes`, `runtime.bufferMaxBytes` and `exceptions.bufferMaxBytes` still apply.
- If a deploy replaces the storage directory, preserve `storage/excubia/` across deploys or run `php artisan excubia:push-runtime` on the running instance first to send buffered data.

### Scheduled Artisan outcomes on Laravel Cloud (#337)

With scheduled-task monitoring enabled, a foreground Artisan command that exits non-zero can now be recorded as `failed` even when Laravel Cloud's `tee` pipeline masks its exit code. Excubia uses a temporary file under `storage/excubia/tasks/` and sets `EXCUBIA_SCHEDULED_TASK_EXIT_FILE` for the process. Leave that variable to Excubia and ensure the scheduler can write to the app's storage directory. Foreground tasks defined using `exec()` still appear as `finished` on Laravel Cloud. See [runtime monitoring](docs/guides/runtime-monitoring.md#how-it-works).
