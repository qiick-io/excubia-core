# Upgrading Excubia

See the [general 1.0 upgrade guide](docs/guides/upgrading.md) when moving from 0.x. The [changelog](CHANGELOG.md) records changes in earlier pre-releases.

## 1.0.0-rc.9 to 1.0.0-rc.10

With the package already constrained to `^1.0@rc`, run `composer update qiick/excubia-core`. This upgrade requires no database migration. Review the cache setting below before updating.

### Configuration

- `cache.ttlHours` in `excubia.json` now accepts at most `720` (30 days). A larger value is a configuration error (exit code `2`). Configs above 720 must lower the value; the default of `24` is unchanged. See the [configuration reference](docs/guides/configuration.md#response-cache).

## 1.0.0-rc.8 to 1.0.0-rc.9

With the package already constrained to `^1.0@rc`, run `composer update qiick/excubia-core`. This upgrade requires no database migration or configuration changes. The report, configuration, push, runtime and exception schemas retain their versions.

### Security and privacy

- Error and warning messages on stderr are written as plain text: control characters are replaced and Symfony console tags are printed literally. Scripts that parse stderr see the same words.
- A response cache entry is treated as committed to the scanned repository when its name matches a git index entry without regard to case or Unicode normalisation. Such an entry is neither read nor cleared; an untracked CI restore still works.
- Exception messages now also mask URL path segments of 16 or more letters, digits, `-` and `_`, and `pw=` values. Update saved searches or dashboards that matched the previous message text. See the [privacy guide](docs/guides/privacy.md#exception-capture).

### Fixed

- In a git repository that uses SHA-256 object ids, an untracked cache entry inside the project is read again instead of being refused.

## 1.0.0-rc.7 to 1.0.0-rc.8

With the package already constrained to `^1.0@rc`, run `composer update qiick/excubia-core`. This upgrade requires no database migration or configuration changes. The report, configuration, push, runtime and exception schemas retain their versions.

### Security and privacy (#366)

Exception payloads now mask `file:` URLs and standalone absolute paths in exception messages before they are written to the local buffer or pushed to your `excubia-app`, using the same rules as other path masking in those messages. Paths under the project root stay relative; paths outside the project are reduced to their file names. Whitespace still delimits paths in free-form text, so paths that contain spaces may be only partially masked. Update saved searches or dashboards that matched the previous message text. See the [privacy guide](docs/guides/privacy.md#exception-capture) for the full masking table.

## 1.0.0-rc.6 to 1.0.0-rc.7

With the package already constrained to `^1.0@rc`, run `composer update qiick/excubia-core`. This upgrade requires no database migration. The report, configuration, push, runtime and exception schemas retain their versions.

### Cache and project inputs

- `cache.directory` in `excubia.json` must resolve inside the scanned project, including through existing parent directories. Relative paths resolve from the project root. Point CI caches at an untracked directory inside the checkout. Excubia ignores and preserves tracked or symbolic-link cache entries, including during `cache:clear`. A split or sparse index makes Excubia treat cache entries as tracked. Entries dated in the future count as cache misses. Check CI cache paths and runner clocks if hit rates change.
- Excubia refuses project inputs larger than 50 MiB and pnpm lockfile YAML nested deeper than 64 levels. Regenerate a lockfile that fails validation and check the file and error named on stderr.
- Review `privacy.skipPackages` patterns if a package disappears from data-source checks. A pattern Excubia cannot evaluate excludes the package from the relevant lookup.

### HTTP and command exit codes

- HTTP response bodies are limited to 8 MiB after decoding. GET redirects follow RFC 3986, apply the HTTPS requirement at each hop (plain HTTP is allowed for loopback hosts), and drop `Authorization`, `Proxy-Authorization` and `Cookie` on a change of scheme, host or effective port. Use the final HTTPS URL if a data source requires credentials at a different origin.
- The [exit-code contract](docs/CONTRACTS.md#exit-codes) uses the same numeric values and precedence as rc.6. A rejected cache directory or project input can now yield `2`. An oversized HTTP response or refused redirect can now surface as an upstream failure. `check` or `push` in strict mode can return `3` for such a failure, and a failed delivery can return `3` from the push commands. A finding at or above `--fail-on` still takes precedence over a strict-mode check failure. CI can keep its existing exit-code mapping and should handle `2` and `3` for these inputs.

When `EXCUBIA_APP_TOKEN` is set, configure a non-blank `EXCUBIA_APP_URL` in the same process environment. A push attempt exits with code `2` before sending if that environment URL is missing or blank, even when `app.url` is set in `excubia.json`. Set both variables wherever you run pushes, including CI jobs and the Laravel scheduler.

### Runtime and exception data

- Runtime cache aggregates now group by the first segment of the key, split on `:`, `.`, `_`, `-` or `/`. For example, `laravel_sessions` now reports `laravel`. Update saved filters and dashboards that use the old prefixes.
- Slow-query and duplicate-query SQL masking now follows the driver and its configured MySQL `modes`, including `ANSI_QUOTES` and `NO_BACKSLASH_ESCAPES`. Exception message masking also covers more credential, email and host formats. Saved searches that match the old text may need to match the masked text instead.

### PHP integration

Use the [public Laravel API](docs/public-api.md) for in-process reporting, local telemetry and host sampling. Replace direct calls to PHP declarations now marked `@internal`, including command classes or internal collectors and parsers, with the documented integration methods or CLI commands. PHP declarations marked `@internal` can change in any release. Applications reading the scheduler heartbeat can keep using `ExcubiaHeartbeatCommand::CACHE_KEY` in the default cache store. For shell automation, use the numeric exit codes even though the PHP `ExitCodeEnum` is internal.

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
