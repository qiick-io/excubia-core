### Changed

- **Schedule.** `excubia:heartbeat` and `excubia:push-runtime` now run every 15 minutes instead of every minute, so a database that suspends when idle can sleep between runs, on the monitored app and on excubia-app. Set `schedule.heartbeatMinutes` and `schedule.pushRuntimeMinutes` in `excubia.json` (1 to 30) to change them.
- **Buffers.** `runtime.bufferMaxBytes` and `exceptions.bufferMaxBytes` now default to 8 MiB instead of 1 MiB, to hold the longer interval without dropping entries.
- **`laravel-scheduler-heartbeat`** warns by default after two heartbeat intervals (30 minutes) instead of 10 minutes.

### Upgrade notes

- `server` and `health` are sampled once per push, so there is one sample every 15 minutes. Exceptions and failed tasks reach excubia-app up to 15 minutes later. For the old behaviour set `"schedule": { "heartbeatMinutes": 1, "pushRuntimeMinutes": 1 }`.
- Upgrade excubia-app first: a version without `EXCUBIA_PUSH_INTERVAL_MINUTES` treats a server as silent after 5 minutes without a sample and sends `health.stale` alerts.
- Older versions of this package reject the `schedule` key: add it only after the upgrade.
