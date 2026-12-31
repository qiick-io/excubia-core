# Excubia — Public contracts

The beta established the initial contracts (#76). A contract change needed before 1.0 ships in a new pre-release first (#88), with the changes listed in the [upgrade notes](../UPGRADING.md). From 1.0.0, incompatible changes wait for a major and compatible additions can ship in a minor. See [`docs/VERSIONING.md`](./VERSIONING.md).

Each contract has a contract test. Most of them compare the code with the committed snapshot [`tests/Fixtures/Contracts/public-contracts.json`](../tests/Fixtures/Contracts/public-contracts.json), so a change fails CI until someone edits that file on purpose. The same snapshot records the [public Laravel API](./public-api.md).

The Laravel PHP API is an additive exception to the pre-1.0 feature freeze. It implements fleet decision D3 of 2026-12-26, which requires a public package API before products depend on the corresponding internal implementation. `1.0.0-rc.5` introduced in-process reporting and telemetry delivery. `1.0.0-rc.6` adds `LocalTelemetryService::validateOptions()` and makes both host sampling interfaces public. The PHP methods reuse the existing report, runtime and exception payloads. Schema and protocol versions remain `1`. See [#345](https://github.com/qiick-io/excubia-core/pull/345) and [#349](https://github.com/qiick-io/excubia-core/pull/349).

## Contracts

| Contract | Source file(s) | Version field | Stability | Contract test |
| --- | --- | --- | --- | --- |
| Report JSON (`--format=json`, push `report` payload) | [`docs/report-schema.json`](./report-schema.json), `src/Renderers/JsonReportRenderer.php` | `schemaVersion` (`1`), schema `x-excubia-version` `1` | stable | `tests/Feature/PublicContractsTest.php` (schema hash), `tests/Unit/Schema/ReportSchemaTest.php`, `tests/Feature/ReportDetailsTest.php` |
| Check ids and their run order (list below) | `src/Checks/*Check.php`, `src/Services/HealthCheckRunnerService.php` | — (additions in a minor) | stable | `PublicContractsTest` (`checkIds`), `tests/Feature/DocumentationCoverageTest.php` |
| Exit codes of `check`, `push`, `excubia:push-runtime` (below) | `src/Enums/ExitCodeEnum.php`, `src/Console/CheckCommand.php`, `src/Console/PushCommand.php`, `src/Laravel/ExcubiaPushRuntimeCommand.php` | — | stable | `PublicContractsTest` (`exitCodes`), `tests/Feature/StrictModeTest.php` (precedence), `tests/Feature/PushCommandTest.php`, `tests/Laravel/PushRuntimeCommandTest.php` |
| `bin/excubia` commands, arguments and options | `bin/excubia`, `src/Console/CheckCommand.php`, `src/Console/PushCommand.php`, `src/Console/ClearCacheCommand.php` | — | stable | `PublicContractsTest` (`cli`), `tests/Feature/CliTest.php` |
| Artisan commands and options | `src/Laravel/ExcubiaCheckCommand.php`, `ExcubiaPushCommand.php`, `ExcubiaPushRuntimeCommand.php`, `ExcubiaHeartbeatCommand.php` | — | stable | `PublicContractsTest` (`artisan`), `tests/Laravel/ArtisanCommandsTest.php` |
| Scheduled entries and the heartbeat cache keys | `src/Laravel/ExcubiaServiceProvider.php`, `src/Laravel/ExcubiaHeartbeatCommand.php`, `src/Laravel/QueueWorkerHeartbeatService.php` | — | stable | `tests/Laravel/ScheduleAndRouteContractTest.php` (`laravel`), `PublicContractsTest` (`artisan.heartbeatCacheKey`, `artisan.workerHeartbeatCacheKeyPrefix`) |
| [Laravel PHP integration](./public-api.md) | `src/Laravel/LaravelReportService.php`, `src/Laravel/LocalTelemetryService.php`, `src/Data/LocalTelemetryOptionsData.php` | package version | introduced in `1.0.0-rc.5`, options validation added in `1.0.0-rc.6` | `tests/Laravel/LaravelIntegrationApiTest.php` (`phpApi`) |
| [Laravel host sampling](#laravel-host-sampling) | `src/Contracts/DiskSpaceContract.php`, `src/Contracts/ServerResourcesContract.php` | package version | public PHP interfaces since `1.0.0-rc.6` | `tests/Laravel/LaravelIntegrationApiTest.php` (`phpApi` and container bindings) |
| `excubia.json` keys | [`excubia.schema.json`](../excubia.schema.json), `src/Configuration/ExcubiaConfigurationLoader.php` | `x-excubia-version` `1` | stable | `PublicContractsTest` (schema hash), `tests/Feature/ExcubiaConfigurationLoaderTest.php`, `DocumentationCoverageTest` |
| Environment variables | `src/Console/PushCommand.php`, `src/Laravel/HealthEndpointService.php`, `src/Laravel/ExcubiaPushRuntimeCommand.php`, `src/Services/GitHubRepositoryApiService.php`, `src/Services/ReleaseService.php` | — | stable | `PublicContractsTest` (`environmentVariables`), `DocumentationCoverageTest` |
| Push envelope and endpoints | [`docs/push-schema.json`](./push-schema.json), `src/Services/ReportPushService.php` | `protocolVersion` (`1`), schema `x-excubia-version` `1` | stable | `PublicContractsTest` (schema hash, `push`), `ReportSchemaTest`, `PushCommandTest` |
| Runtime batch payload | [`docs/runtime-schema.json`](./runtime-schema.json), `src/Laravel/RuntimeCollectorService.php`, `src/Enums/RuntimeTypeEnum.php` (histogram bounds) | envelope `protocolVersion`, schema `x-excubia-version` `1` | stable | `PublicContractsTest` (schema hash, `push.runtimeHistogramBoundsMs`), `tests/Laravel/RuntimeMonitoringTest.php` |
| Exception batch payload | [`docs/exception-schema.json`](./exception-schema.json), `src/Laravel/ExceptionPayloadService.php` | envelope `protocolVersion`, schema `x-excubia-version` `1` | stable | `PublicContractsTest` (schema hash), `tests/Laravel/ExceptionPayloadTest.php` |
| Health endpoint response, header and path | [`docs/health-endpoint.md`](./health-endpoint.md), `src/Laravel/HealthEndpointService.php`, `src/Renderers/OhDearHealthRenderer.php` | — (Oh Dear application health format) | stable | `PublicContractsTest` (`healthEndpoint`), `ScheduleAndRouteContractTest` (`laravel.routes`), `tests/Laravel/HealthEndpointTest.php` |
| SARIF rule ids, fingerprint key and report `fingerprint` | `src/Renderers/SarifRenderer.php`, `src/Data/FindingData.php` | SARIF `2.1.0`, key `excubiaFinding/v1` | stable | `PublicContractsTest` (`checkIds`, `sarif`), `tests/Feature/SarifReportTest.php` |
| GitHub Action inputs, defaults and outputs | [`action.yml`](../action.yml) | the action ref (`@v1`) | stable | `PublicContractsTest` (`action`), `.github/workflows/action-test.yml`, `tests/Feature/ActionInstallLockTest.php` |
| `skipReason` values | `src/Enums/SkipReasonEnum.php`, `docs/report-schema.json` | report `schemaVersion` | stable | `PublicContractsTest` (`skipReasons`), `ReportSchemaTest` |
| Upgrade step `kind` values | `src/Enums/UpgradeStepKindEnum.php`, `docs/report-schema.json` | report `schemaVersion` | stable | `PublicContractsTest` (`upgradeStepKinds`), `UpgradePlanServiceTest` |

## Details

### Check ids

In run order, the same list and order as `checkIds` in the snapshot (`PublicContractsTest` fails when this table and the snapshot differ):

| # | Check id |
| --- | --- |
| 1 | `php-eol` |
| 2 | `laravel-eol` |
| 3 | `node-eol` |
| 4 | `composer-advisories` |
| 5 | `npm-advisories` |
| 6 | `composer-abandoned` |
| 7 | `composer-stale` |
| 8 | `laravel-next-blocker` |
| 9 | `laravel-debug-mode` |
| 10 | `laravel-production-caches` |
| 11 | `laravel-pending-migrations` |
| 12 | `laravel-failed-jobs` |
| 13 | `laravel-scheduler-heartbeat` |
| 14 | `laravel-maintenance-mode` |
| 15 | `laravel-app-key` |
| 16 | `laravel-session-security` |
| 17 | `laravel-cors-wildcard` |
| 18 | `laravel-production-drivers` |
| 19 | `laravel-log-level` |
| 20 | `laravel-dev-packages` |
| 21 | `dependency-licenses` |
| 22 | `laravel-database` |
| 23 | `laravel-cache` |
| 24 | `laravel-storage` |
| 25 | `laravel-disk-space` |
| 26 | `laravel-queue-backlog` |
| 27 | `php-platform-requirements` |
| 28 | `env-example-sync` |
| 29 | `composer-outdated` |
| 30 | `laravel-queue-workers` |
| 31 | `npm-outdated` |
| 32 | `laravel-backups` |
| 33 | `laravel-database-connections` |
| 34 | `laravel-database-size` |
| 35 | `laravel-redis-memory` |
| 36 | `php-opcache` |
| 37 | `php-production-ini` |
| 38 | `laravel-octane-config` |
| 39 | `laravel-reverb` |
| 40 | `laravel-cashier` |
| 41 | `laravel-api-tokens` |

Ids 1 to 14 are the 1.0.0-beta.1 set; every later id was appended, additively. The id and its meaning (what it checks) are the contract; its default severity can change in a minor (`docs/VERSIONING.md`). New check ids are appended, so every existing id keeps its position. `upgrade-plan` is a report section, not a check id.

### Exit codes

| Code | `ExitCodeEnum` | `check` | `push` | `excubia:push-runtime` |
| --- | --- | --- | --- | --- |
| `0` | `NoFindingsAtOrAboveFailOn` | no finding at or above `--fail-on` | sent | sent, nothing to send, or both opt-ins off |
| `1` | `FindingsAtOrAboveFailOn` | a finding at or above `--fail-on` | — | — |
| `2` | `UsageOrConfigurationError` | usage or configuration error | configuration error | configuration error |
| `3` | `DataSourceFailure` | strict mode only: a check skipped because a data source failed | app rejected the token, answered an error or was unreachable; strict mode: a data source failure (nothing sent) | app rejected the token, answered an error or was unreachable (the batch is kept) |

Precedence when several apply: `2` > `1` > `3`. The Artisan aliases `excubia:check` and `excubia:push` return the same codes as `check` and `push`.

### Commands and options

- `bin/excubia check [path]`: `--format` (`table`, `json`, `markdown`, `sarif`), `--output`, `--fail-on` (`critical`, `high`, `medium`, `low`, `none`), `--only`, `--skip`, `--no-dev`, `--offline`, `--no-cache`, `--config`, `--no-banner`, `--strict`.
- `bin/excubia push [path]`: `--config`, `--strict`, `--deploy` (#129).
- `bin/excubia cache:clear [path]`: `--config`. It is the only cache command, and it exists only in `bin/excubia`, not in Artisan.
- `php artisan excubia:check`: the `check` options, no `path` (the app base path).
- `php artisan excubia:push`: `--config`, `--strict`, `--deploy` (#129).
- `php artisan excubia:push-runtime`: `--config`.
- `php artisan excubia:heartbeat`: no options.

Symfony Console's global options (`-q`, `-v`, `--version`, …) come with the framework and are not frozen by Excubia.

### Scheduled entries and heartbeat keys

The service provider schedules `excubia:heartbeat` every `schedule.heartbeatMinutes`, always, and `excubia:push-runtime` every `schedule.pushRuntimeMinutes` when `runtime.enabled` or `exceptions.enabled` is true. Both default to 15 (`*/15 * * * *`); up to 1.0.0-rc.3 both ran every minute.

Scheduler heartbeat (#205): `excubia:heartbeat` stores the time of its run under the cache key `excubia:scheduler-heartbeat` in the app's default cache store. Value: an integer, the Unix time in seconds (UTC); no expiry, overwritten on every run. Readers in the same app and cache store, such as `laravel-scheduler-heartbeat` and the excubia-app System page, take a missing or non-integer value as "the scheduler never ran". The key name and the value format are stable (`ExcubiaHeartbeatCommand::CACHE_KEY`, snapshot `artisan.heartbeatCacheKey`, and `tests/Laravel/ScheduleAndRouteContractTest.php` checks this paragraph against the constant and the stored value).

The provider also always registers the queue worker heartbeat (#151, additive): a queue worker stores the Unix time under `excubia:worker-heartbeat:<connection>:<queue>` in the default cache store, at most once a minute per connection and queue, for `laravel-queue-workers`. The prefix `excubia:worker-heartbeat:` is in the snapshot (`artisan.workerHeartbeatCacheKeyPrefix`).

The health endpoint (#172, additive) stores a web-SAPI snapshot of the OPcache status and production php.ini booleans under `excubia:php-runtime:web` in the default cache store, at most once an hour and for 24 hours, for `php-opcache` and `php-production-ini`. The key is in the snapshot (`artisan.phpWebRuntimeCacheKey`).

### Configuration and environment

- `excubia.json` keys: every key in `excubia.schema.json` (`failOn`, `includeDev`, `strict`, `checks.*`, `ignore[]`, `cache`, `release`, `app`, `privacy`, `healthEndpoint`, `runtime`, `exceptions`, `schedule`), with the types and defaults in the [configuration reference](./guides/configuration.md). Unknown keys stay a configuration error. `cache.ttlHours` accepts at most 720 (30 days) since the release after 1.0.0-rc.9; a larger value is a configuration error.
- Environment variables: `EXCUBIA_APP_URL` and `EXCUBIA_APP_TOKEN` (override `app.url` / `app.token`), `EXCUBIA_RELEASE` (release identifier, #129), `EXCUBIA_HEALTH_SECRET` (health endpoint secret, at least 32 characters), `EXCUBIA_SERVER_NAME` (server name of `server` runtime aggregates, wins over `runtime.server.name`, #162; an invalid value falls back to the hashed id with a warning), `EXCUBIA_INSIDE_SCHEDULER` (set to `1` by Excubia itself while `schedule:run`, `schedule:work` or `schedule:test` runs, so the task processes it starts are not counted as `command`, #152; not meant to be set by hand), `EXCUBIA_SCHEDULED_TASK_EXIT_FILE` (set by Excubia itself on Laravel Cloud for a foreground scheduled task process: the file under `storage/excubia/tasks/` its Artisan command writes its exit code to, so a failure Laravel Cloud's `tee` hides is still `failed`; not meant to be set by hand), `GITHUB_TOKEN` (optional, GitHub API rate limit). The release is also read, in this order, from `GITHUB_SHA`, `CI_COMMIT_SHA`, `VERCEL_GIT_COMMIT_SHA`, `FORGE_DEPLOY_COMMIT` and `LARAVEL_CLOUD_COMMIT` (`ReleaseService::PLATFORM_VARIABLES`); this list and order are part of the contract.

### Push protocol

Envelope `protocolVersion: 1` with `batchId` (UUID v4) and `sentAt`, `Authorization: Bearer <token>`:

| Endpoint | `type` | Payload |
| --- | --- | --- |
| `POST {url}/api/v1/reports` | — | `report` (`docs/report-schema.json`) |
| `POST {url}/api/v1/runtime` | `runtime` | `runtime` (`docs/runtime-schema.json`, `bucketSeconds` `60`) |
| `POST {url}/api/v1/exceptions` | `exceptions` | `exceptions` (`docs/exception-schema.json`) |

The `/api/v1` prefix is part of the contract from 1.0.0-rc.4 (decision of 2026-12-27; up to rc.3 the paths were `/api/reports`, `/api/runtime` and `/api/exceptions`). excubia-app serves the old paths as deprecated aliases until 2.0. When a `/api/v1` endpoint answers `404`, excubia-core sends the same envelope once to the old path on the same host, with the same `batchId` and without HTTP retries, so a newer excubia-core keeps working with an excubia-app from before `/api/v1`; any other status is reported as it is. Both the aliases and this fallback go away in 2.0.

Optional, additive fields from #129 (versions stay `1`): report `release` and `deployedAt` (`push --deploy`), `runtime.release` and `exceptions.release` (one value per batch, not part of the exception fingerprint).

Forward compatibility for consumers of the push protocol (#250; wording only, versions and schemas unchanged):

- **Runtime entries of an unknown type.** An app must accept a runtime entry whose `type` it does not know, whatever its shape. Such an entry may carry nested objects and lists, and it may lack every field except `type`, including `bucket`, `count` and `errorCount`. The app skips the entry without reading its other fields and stores the rest of the batch. An unknown type never makes the whole batch fail, the same rule as for the additive types below (#132).
- **Push answers.** A 2xx answer is a JSON object that may carry keys this version of excubia-core does not know. excubia-app answers runtime and exception batches with `capabilities` (qiick-io/excubia-app#240). excubia-core reads no key of a push answer and ignores unknown ones. Any other client of an excubia-app must ignore them too.
- **`docs/runtime-schema.json` and unknown types.** `aggregates.items` is a strict `oneOf` of the `$defs` this version sends, so a batch from a newer excubia-core with a new type fails validation against an older copy of the schema. The schema describes what excubia-core sends; the rules above say what a consumer must accept. A third-party consumer that validates batches with the schema should validate each entry of a type it knows against that type's `$defs` and skip the others. It should not validate the whole `aggregates` array as one. excubia-app does not validate batches with the schema. Whether a later minor adds a fallback branch for unknown types to the schema is an open question (design question Q11, #247).

Optional, additive field from #203 (versions stay `1`): report `environment` and `runtime.environment`, the Laravel environment (`app.env`) such as `production` or `staging`, 1 to 64 of `A-Z a-z 0-9 _ -` (no dot, so never a hostname); a value that does not match is omitted. The report carries it from `php artisan excubia:check` and `excubia:push` only (the standalone CLI omits it), and a runtime batch carries one value for every entry. Exception groups already carry their own required `environment` (`docs/exception-schema.json`). An app treats a missing `environment` as unknown.

Additive runtime aggregate types from #132 (versions stay `1`): `requestMemory`, `jobMemory`, `queueWait`, `cache`, `mail`, `notification` and `logLevel`, with the metric fields `totalMb`, `maxMb`, `hits`, `misses`, `writes` and `deletes`, and the `excubia.json` keys `runtime.requestMemory`, `runtime.jobMemory`, `runtime.queueWait`, `runtime.cache`, `runtime.mail`, `runtime.notifications` and `runtime.logLevels` (each `enabled`, default `false`, and `sampleRate`). The five 1.0.0-beta.1 types keep their shape and their default (on). An app must accept a runtime batch that holds an aggregate type it does not know and skip those entries, so a newer `excubia-core` can push to an older app; the new types are off by default so an older app does not receive them unless the user turns them on.

Additive log channel from #174 (versions stay `1`): an optional `channel` dimension on the `logLevel` aggregate, the name of the configured logging channel (a stack reports the stack's name). It is omitted when the channel is unknown (on-demand channels, a hand-fired `MessageLogged`, entries from an older `excubia-core`); an app groups an entry without `channel` as its own row, and it never merges with one that has it.

Additive runtime aggregate type from #133 (versions stay `1`): `deprecation`, with the dimensions `source`, `message` and `phpVersion`, and the `excubia.json` key `runtime.deprecations` (`enabled`, default `false`, and `sampleRate`).

Additive latency histogram from #147 (versions stay `1`): an optional `histogram` metric field on the `request`, `slowQuery`, `job`, `scheduledTask`, `outgoingHttp` and `queueWait` aggregates, `$defs.histogram` in `docs/runtime-schema.json`. It is a list of 12 integer counts that add up to `count`. The bucket upper bounds are part of the contract: `5`, `10`, `25`, `50`, `100`, `250`, `500`, `1000`, `2500`, `5000` and `10000` ms, inclusive, then one overflow bucket (above `10000` ms). They are the same for every type and are defined once, as `RuntimeTypeEnum::HISTOGRAM_BOUNDS_MS`; the schema's `x-excubia-bucket-bounds-ms` and the snapshot's `push.runtimeHistogramBoundsMs` are checked against it. Two histograms merge by adding them element by element. When only one side of a merge has a histogram, or the lengths differ, the merged entry has none, so a histogram never disagrees with `count`; an app must accept entries without one. Percentiles are linear interpolation inside a bucket, with the recipe in the schema.
Additive runtime aggregate type from #148 (versions stay `1`): `duplicateQuery`, with the dimensions `origin` (`request` or `job`), `name`, `sql` (normalised: literals as `?`, `IN` lists as `IN (…)`, whitespace collapsed, at most 2000 characters) and `connection`, the metric fields `totalRepeats` (summed on merge) and `maxRepeats` (larger wins on merge), and the `excubia.json` key `runtime.duplicateQueries` (`enabled`, default `false`, `sampleRate`, and `threshold`, integer at least `2`, default `5`). `count` is the number of requests or jobs in which the shape ran at least `threshold` times. The `slowQuery` `sql` is unchanged.
Additive runtime aggregate type from #149 (versions stay `1`): `server`, with the dimension `server` (`EXCUBIA_SERVER_NAME`, #162, else `runtime.server.name`, else 12 hex characters of sha256(hostname + sha256(app key)); never the hostname), the nullable gauge fields `loadAverage1`, `loadAverage5`, `loadAverage15`, `cpuCores`, `memoryUsedMb`, `memoryTotalMb`, `diskUsedGb` and `diskTotalGb` (the larger value wins on merge; null only when both sides are null), and the `excubia.json` key `runtime.server` (`enabled`, default `false`, `sampleRate`, and `name`, 1 to 64 of `A-Z a-z 0-9 . _ -`). One sample per `excubia:push-runtime` run on each server.

Additive container-aware server metrics from #173 (versions stay `1`): two optional fields on the `server` aggregate. `cpuLimit` is a nullable gauge (number, may be fractional, the larger value wins on merge): the cgroup CPU quota in cores, null without a quota. `isContainer` is a boolean metric field, not a dimension: true when a cgroup memory limit or CPU quota applies; on merge, true when either side is true, and a missing value counts as false. With a cgroup memory limit below the machine's memory, `memoryUsedMb` and `memoryTotalMb` are the container's (usage minus inactive page cache, out of the limit) instead of the host's. `cpuCores` stays an integer and keeps its meaning (logical cores from `/proc/cpuinfo`). Entries written before #173 have neither field; an app reads a missing `isContainer` as false and a missing `cpuLimit` as null.

Additive runtime aggregate type from #152 (versions stay `1`): `command`, Artisan command runs with the dimensions `command` (the command name, never arguments or options) and `exitCodeClass` (`"0"`, `"1"` or `"other"`), the duration metric fields `totalMs` and `maxMs` with the optional `histogram`, `errorCount` for a non-zero exit code, and the `excubia.json` key `runtime.commands` (`enabled`, default `false`, `sampleRate`, and `ignore`, a list of command names or `*` patterns that replaces the default `schedule:run`, `schedule:work`, `queue:work`, `queue:listen`, `horizon*`, `tinker`; `excubia:*` is always excluded). Only the top-level command of a process counts, and commands run by the scheduler stay `scheduledTask` only.

Mail failures from #175 (versions stay `1`, no new field): the `mail` aggregate keeps its shape and `errorCount` keeps its meaning (failed sends). Only the source changed in `docs/runtime-schema.json`: a `MessageSending` with no `MessageSent` by the end of its scope is one failed send, with or without exception capture, instead of a transport exception seen by exception capture.

Additive runtime aggregate type from #188 (versions stay `1`): `health`, minute-level samples of the fast Artisan checks, with the dimensions `server` (as for `server`) and `checkId`, and the metric fields `status` (`pass`, `warn`, `fail`, `skipped`; the worst wins on merge: fail > warn > pass > skipped), `severity` (the most serious wins), `findingCount` (the larger wins) and `fingerprints` (the report's finding fingerprints of the warn and fail findings, sorted, at most 20; union on merge); `errorCount` counts fail samples. `$defs.health` in `docs/runtime-schema.json`, and the `excubia.json` key `runtime.health` (`enabled`, default `false`; `sampleRate`; `checks`, a subset of `laravel-database`, `laravel-cache`, `laravel-storage`, `laravel-disk-space`, `laravel-queue-backlog`, `laravel-queue-workers`, `laravel-scheduler-heartbeat`, `laravel-redis-memory`, `laravel-maintenance-mode`, default all; `checkBudgetMs`, default `3000`; `totalBudgetMs`, default `15000`).

Additive runtime aggregate types from #198 (versions stay `1`), recorded only when the Laravel AI SDK (`laravel/ai`) is installed: `ai`, with the dimensions `operation` (`agent`, `image`, `embeddings`, `transcription`, `reranking`, `audio`), `agent` (agent class, present for `agent` only), `provider` and `model`; the metric fields `count` (attempts), `errorCount` (failed attempts), `failoverCount` (summed on merge), `totalMs`, `maxMs` and the optional `histogram`, and the nullable usage counts `inputTokens`, `outputTokens`, `cacheReadInputTokens`, `cacheWriteInputTokens`, `reasoningTokens`, `imageInputTokens`, `imageOutputTokens` (integers), `audioSeconds` and `searchUnits` (numbers), always present, summed on merge and null only when every entry is null. `aiTool`, with the dimensions `agent` and `tool` (class names), `count`, `errorCount` (`ToolFailed`), `totalMs`, `maxMs` and the optional `histogram`. `$defs.ai`, `$defs.aiTool`, `$defs.usageCount` and `$defs.usageAmount` in `docs/runtime-schema.json`, and the `excubia.json` keys `runtime.ai` and `runtime.aiTools` (`enabled`, default `false`; `sampleRate`).

Additive `ai` operation from #201 (versions stay `1`): `operation` `classification`, from the Laravel AI SDK's `Classifying`, `Classified` and `ClassificationFailed` events, with the same timing (start to done or failed through the invocation id), the same failover counting (`ProviderFailedOver`) and the usage of its `TextUsage`; no `agent`. Never the classified text or data, the questions, attachments or answers. An app must accept an `operation` value it does not know.

Additive check id and runtime aggregate type from #213 (versions stay `1`), for Laravel Octane, which is not a dependency: the check id `laravel-octane-config` (appended, Artisan only, skipped without `laravel/octane`) with the finding `details` `server` and `maxRequests` (`$defs.laravelOctaneConfigDetails` in `docs/report-schema.json`). The runtime type `octane`, recorded only when `laravel/octane` is installed, with the dimensions `server` (as for `server`), `octaneServer` (`swoole`, `roadrunner`, `frankenphp`, `unknown`) and `workerType` (`http`, `task`), and the metric fields `count`, `errorCount` (worker errors), `workerStarts`, `workerStops`, `requests`, `tasks`, `ticks` and `totalRequestsAtStop` (summed on merge), `maxRequestsAtStop` (integer, the larger wins) and `maxMb` and `maxGrowthMb` (MiB, the larger wins), all always present. `$defs.octane` in `docs/runtime-schema.json`, and the `excubia.json` key `runtime.octane` (`enabled`, default `false`; `sampleRate`). An app must accept an `octaneServer` or `workerType` value it does not know.

Additive check id and runtime aggregate type from #215 (versions stay `1`), for Laravel Reverb, which is not a dependency: the check id `laravel-reverb` (appended, Artisan only, skipped without `laravel/reverb`, when Reverb is not the default broadcast driver or names no host) with the finding `details` `isReachable` and `latencyMs` (`$defs.laravelReverbDetails` in `docs/report-schema.json`); never the host or port. The runtime type `reverb`, recorded only when `laravel/reverb` is installed, in the `reverb:start` process, with the dimensions `server` (as for `server`) and `appId` (the Reverb app id, or a 12-character sha256 prefix when it is not 1 to 32 characters of `A-Z a-z 0-9 _ -`; `unknown` for a channel event outside an app scope), and the metric fields `count`, `errorCount`, `connectionsOpened`, `connectionsPruned`, `connectionsRejected`, `messagesReceived`, `messagesSent`, `publicChannelsCreated`, `privateChannelsCreated`, `presenceChannelsCreated`, `publicChannelsRemoved`, `privateChannelsRemoved` and `presenceChannelsRemoved` (summed on merge) and `maxConnections` (integer gauge, the larger wins), all always present. `$defs.reverb` in `docs/runtime-schema.json`, and the `excubia.json` key `runtime.reverb` (`enabled`, default `false`; `sampleRate`).

Additive check id and runtime aggregate type from #217 (versions stay `1`), for Laravel Cashier (`laravel/cashier`, Stripe) and Cashier Paddle (`laravel/cashier-paddle`), neither a dependency: the check id `laravel-cashier` (appended, Artisan only, skipped when neither is installed) with the finding `details` `provider`, `isWebhookSecretConfigured`, `isWebhookRouteRegistered` and `hasTestKeys` (`$defs.laravelCashierDetails` in `docs/report-schema.json`); booleans only, never a key, secret or prefix. The runtime type `billingWebhook`, recorded only when Cashier is installed, with the dimensions `provider` (`stripe`, `paddle`) and `eventType` (the provider's event type when it matches `^[a-z0-9_.]{1,64}$`, else `unknown`), and the metric fields `count` (received), `errorCount` (a 5xx before Cashier's handler returned), `handledCount`, `paymentFailedCount`, `paymentActionRequiredCount` and `subscriptionCanceledCount` (summed on merge), `totalMs`, `maxMs` and the optional `histogram`, all but `histogram` always present. `$defs.billingWebhook` in `docs/runtime-schema.json`, and the `excubia.json` key `runtime.billing` (`enabled`, default `false`; `sampleRate`). An app must accept a `provider` or `eventType` value it does not know.

Additive check id and runtime aggregate type from #219 (versions stay `1`), for Laravel Sanctum (`laravel/sanctum`) and Laravel Passport (`laravel/passport`), neither a dependency: the check id `laravel-api-tokens` (appended, Artisan only, skipped when neither is installed) with the finding `details` `$defs.laravelApiTokensDetails` in `docs/report-schema.json`, one of `laravelApiTokensSanctumDetails` (`provider` `sanctum`, `expirationMinutes`, `hasStatefulWildcard`, `isStatefulEmpty`, `tokenCount`, `nonExpiringTokenCount`, `staleTokenCount`, `neverUsedTokenCount`) or `laravelApiTokensPassportDetails` (`provider` `passport`, `hasKeys`, `isPrivateKeyTooOpen`, `accessTokenLifetimeMinutes`, `refreshTokenLifetimeMinutes`, `personalAccessTokenLifetimeMinutes`, `personalAccessClientCount`); counts, minutes and booleans only. Subjects `sanctum.expiration`, `sanctum.stale-tokens`, `sanctum.stateful`, `passport.keys`, `passport.key-permissions`, `passport.token-lifetimes`, else `sanctum` / `passport` for the info row. The runtime type `auth`, with the dimension `guard` (the guard name when it matches `^[A-Za-z0-9_.-]{1,64}$`, else `unknown`; lockouts under `auth.defaults.guard`, Sanctum token authentications under `sanctum`) and the metric fields `count`, `errorCount` (failed logins), `loginCount`, `lockoutCount` and `tokenAuthenticationCount` (summed on merge), all always present. `$defs.auth` in `docs/runtime-schema.json`, and the `excubia.json` key `runtime.auth` (`enabled`, default `false`; `sampleRate`). An app must accept a `guard` it does not know.

Additive runtime aggregate type from #221 (versions stay `1`), for Laravel Scout (`laravel/scout`), not a dependency: the runtime type `scout`, recorded only when Scout is installed, with the dimensions `model` (the model class, or `unknown`), `engine` (`scout.driver` when it matches `^[A-Za-z0-9_.-]{1,64}$`, else `unknown`) and `operation` (`index`, `remove`, `search`), and the metric fields `count`, `errorCount` (failed index jobs) and `modelCount` (summed on merge), all always present, plus `totalMs`, `maxMs` and the optional `histogram` on `index` and `remove` entries only (a `search` entry has no duration). `$defs.scout` in `docs/runtime-schema.json`, and the `excubia.json` key `runtime.scout` (`enabled`, default `false`; `sampleRate`). An app must accept an `engine` or `operation` it does not know.

Additive runtime aggregate type from #225 (versions stay `1`), for Laravel Pennant (`laravel/pennant`), not a dependency: the runtime type `pennant`, recorded only when Pennant is installed, with the dimension `feature` (the feature name when it matches `^[A-Za-z0-9_.:\\-]{1,128}$`, else the first 12 hex characters of its sha256) and the metric fields `count`, `errorCount` (always 0), `activeCount`, `inactiveCount`, `resolvedCount` and `unknownCount` (summed on merge), all always present. `$defs.pennant` in `docs/runtime-schema.json`, and the `excubia.json` key `runtime.pennant` (`enabled`, default `false`; `sampleRate`).

### Health endpoint

`GET /excubia/health` by default (`healthEndpoint.path`), route name `excubia.health`, secret in the `oh-dear-health-check-secret` header compared with `EXCUBIA_HEALTH_SECRET`; a wrong or missing secret is `404`. The response is `{finishedAt, checkResults[]}` with `name`, `label`, `status`, `notificationMessage`, `shortSummary`, `meta` per entry; statuses `ok`, `warning`, `failed`, `skipped`, `crashed`; `excubia-run` for the crashed and not-run-yet entries. The wording of `notificationMessage` and `shortSummary` is not frozen. Full description: [`docs/health-endpoint.md`](./health-endpoint.md).

### SARIF and fingerprints

One SARIF rule per check id (the rule id is the check id), one result per `fail` or `warn` finding, `partialFingerprints` key `excubiaFinding/v1`. The value, and the report's per-finding `fingerprint`, is `sha256(checkId + "\0" + subject + "\0" + (advisoryId ?? ""))` as lowercase hex. SARIF levels follow the severity (`critical` and `high` → `error`, `medium` → `warning`, `low` and `info` → `note`); locations are project-relative manifest paths (`npm-advisories`: the JavaScript lockfile the report read, `package-lock.json`, `yarn.lock` or `pnpm-lock.yaml`; `dependency-licenses`: `composer.lock` or that JavaScript lockfile, by the finding's ecosystem; `env-example-sync`: `.env.example`).

Additive schedule inventory from #146 (versions stay `1`): an optional top-level report `schedule`, set by `php artisan excubia:check` and `excubia:push` only, one `{taskId, task, expression, timezone, withoutOverlapping, onOneServer, runsInMaintenanceMode, environments}` per event of the app's schedule (`$defs.scheduledTask` in `docs/report-schema.json`), plus an optional `lateAfterMinutes` with the configured grace; an optional `taskId` dimension on the runtime `scheduledTask` aggregates; and the `excubia.json` key `checks.laravel-scheduler-heartbeat.lateAfterMinutes` (integer ≥ 1, default `5`), sent on each entry; an app applies `5` when an entry has none. `task` uses the same naming as the runtime aggregates (#109), and `taskId` is `sha256(task + "\0" + expression)` as lowercase hex in both places, so an app matches runs to schedule entries by it. The naming and the `taskId` recipe are part of the contract. Excubia does not compute missed runs; the app does, from the inventory and the runs.

Additive report fields from #21 (`schemaVersion` stays `1`): top-level `javascriptLockfile` and `npm-advisories` `details.lockfile`, both `package-lock.json`, `yarn.lock` or `pnpm-lock.yaml`.

Additive report field from #204 (`schemaVersion` stays `1`): `dependency-licenses` `details.kind`, `denied` (in `checks.dependency-licenses.denied`, fail, high), `copyleft` (strong copyleft, warn, medium) or `unknown` (missing or unknown license, warn, low). Every finding carries it from 1.0.0-beta.4; it is optional in the schema, so an app falls back to status and severity for reports from older versions.

### GitHub Action

Inputs (default): `path` (`.`), `fail-on` (`critical`), `only` (empty), `skip` (empty), `github-token` (empty), `upload-sarif` (`true`), `php-version` (`8.4`). Outputs: `sarif-file`, `exit-code` (the `check` exit code above).

### `skipReason`

`data-source-failure`, `offline`, `not-applicable`. Only `data-source-failure` can make strict mode exit `3`.

### Upgrade step `kind`

`composer-advisory`, `npm-advisory`, `php-eol`, `next-major-blocked`, `laravel-eol`, `composer-abandoned`, `composer-stale`, `composer-patch`, `npm-patch`, `license-review`. Optional, additive fields from #276 (versions stay `1`, pre-release `v1.0.0-rc.2` per #88): each `upgradePlan` step adds `kind`, `targetMajor` and `packages` (`{name, ecosystem, installed, target}`) next to `stepNumber` and `message`, whose text is unchanged. Meanings are in `docs/SPEC.md` section 4 and the schema `description`. New kinds are appended; a consumer must accept a value it does not know, and treat a step without `kind` (a report from an older core) as message only.

## Laravel host sampling

Laravel apps can bind implementations of these interfaces in the application container to provide deterministic runtime samples. Disk readings concern the filesystem holding the directory passed by the sampler, which is the application's storage directory for server samples.

| Interface | Method | Return value |
| --- | --- | --- |
| `Qiick\Excubia\Contracts\DiskSpaceContract` | `usedPercent(string $directory): ?int` | Whole percent used, rounded down, or `null` if unavailable. |
| | `usage(string $directory): ?array` | `array{usedBytes: float, totalBytes: float}` in bytes, or `null` if unavailable. |
| `Qiick\Excubia\Contracts\ServerResourcesContract` | `loadAverages(): ?array` | `array{0: float, 1: float, 2: float}` for the 1-, 5-, and 15-minute averages, or `null` if unavailable. |
| | `cpuCoreCount(): ?int` | Logical CPU cores, or `null` if unavailable. |
| | `memory(): ?array` | `array{usedBytes: int, totalBytes: int}` in bytes, or `null` if unavailable. Use container memory when a container memory limit applies. |
| | `cpuLimit(): ?float` | Effective CPU cores from the container quota, possibly fractional, or `null` if there is no quota. |
| | `isContainer(): bool` | Whether a cgroup memory or CPU limit applies. |

## Internal

The table and the [public Laravel API](./public-api.md) define the supported interfaces. Internal details can change in any release:

- PHP classes, interfaces, enums, methods and constants under `src/` that are outside the public Laravel API are marked `@internal`. This includes the PHP declarations that implement CLI, Artisan and wire contracts.
- The wording of finding messages, fix hints, stderr messages and health `notificationMessage` / `shortSummary` texts.
- The layout of the table and Markdown output, the banner, and the SARIF `message.text`, `name` and `helpUri`.
- File names and formats of the local buffers and stores under `storage/excubia/` and of the response cache.
- Results that change because an upstream data source changed.

## Changing a contract

`PublicContractsTest` and `ScheduleAndRouteContractTest` fail with a message that names this file. If the change is deliberate:

1. Check [`docs/VERSIONING.md`](./VERSIONING.md): an addition is a minor, a removal or an incompatible change waits for a major (with a deprecation first).
2. Update `tests/Fixtures/Contracts/public-contracts.json` with the new values from the test failure.
3. Update this table, the user docs and the schema `description`s, and add a `changelog.d/` fragment.
4. When a schema's version field changes (`schemaVersion`, `protocolVersion`), bump its `x-excubia-version` too.
