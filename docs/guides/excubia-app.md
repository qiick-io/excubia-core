# Push to excubia-app

`excubia push` runs the same checks as `excubia check` and sends the JSON report to your own self-hosted [`excubia-app`](https://github.com/qiick-io/excubia-app), the multi-project dashboard. The app never reads your project or polls it: projects push. Nothing is sent until you configure an app URL and a project token.

## 1. Get a URL and a token

In `excubia-app`, register the project and copy its push token. The URL is the app's base URL, for example `https://excubia.example.com`.

## 2. Configure

Set both in the environment:

```bash
EXCUBIA_APP_URL=https://excubia.example.com
EXCUBIA_APP_TOKEN=your-project-token
```

Or put the URL in `excubia.json` and keep only the token in the environment:

```json
{ "app": { "url": "https://excubia.example.com" } }
```

The environment wins over `app.url` / `app.token`. Keep the token out of committed files: `app.token` still works, but `check`, `push`, `excubia:check`, `excubia:push` and `excubia:push-runtime` print a warning on stderr when it is set (`app.token is set in excubia.json; prefer EXCUBIA_APP_TOKEN so the token is not committed.`). Excubia reads the variables with `getenv()`, not through Laravel config: with `php artisan config:cache`, `.env` is not loaded into the process, so set them in the real process environment (PHP-FPM pool, container, systemd unit, CI secrets).

The scheduler runs each command in its own process, so the variables must also be set where `schedule:run` runs (the cron or `schedule:work` environment), not only for the web server. A scheduled push without a token exits `2` and shows as failed in the scheduler.

The URL must be HTTPS. Plain HTTP is accepted only for `localhost`, `127.0.0.1` and `[::1]`, which is useful to try it against a local app.

## 3. Send a report

```bash
vendor/bin/excubia push        # any project
php artisan excubia:push       # Laravel; also sends the posture checks
```

On success it prints `Report sent to excubia-app (batch <uuid>).` and exits `0`, whatever the findings.

| Exit code | Meaning |
| --- | --- |
| `0` | Sent. Findings do not change it. |
| `2` | Configuration error: missing URL or token, plain HTTP to a host other than localhost, missing `composer.lock`, invalid `excubia.json`. |
| `3` | The app rejected the token (401/403), answered an error, or could not be reached. With `--strict`, also a check skipped because a data source failed: then nothing is sent. |

`push --strict` (or `"strict": true`) makes sure the app never stores an incomplete report as if it were the full picture.

## From the scheduler

Send a report every day, so the app sees new advisories and EOL dates even when nobody deploys:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('excubia:push')->daily();
```

When an excubia-app URL is set and no scheduled `excubia:push` runs at least once a day (hourly is fine, weekly is not), `excubia:check` and `excubia:push` add a medium `laravel-scheduler-heartbeat` finding with the subject `excubia:push` and this line as its fix, so a report that only arrives at deploys explains why it goes stale.

The server needs the usual scheduler cron:

```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

Install the package without `--dev` (`composer require qiick/excubia-core`) so the command exists in production.

## After a deploy

Push from the deploy job so the app reflects what is live:

```yaml
# GitHub Actions, after the deploy step
- run: vendor/bin/excubia push
  env:
    EXCUBIA_APP_URL: ${{ vars.EXCUBIA_APP_URL }}
    EXCUBIA_APP_TOKEN: ${{ secrets.EXCUBIA_APP_TOKEN }}
```

Or run `php artisan excubia:push` on the server as the last step of the deploy script (Envoyer, Forge, Deployer hooks), which also includes the posture checks of the deployed app.

Add `--deploy` to that post-deploy push (`vendor/bin/excubia push --deploy`, `php artisan excubia:push --deploy`): the report then carries `deployedAt`, and the app draws a deploy marker for its `release`. On success it prints `Deploy marker and report sent to excubia-app (batch <uuid>).` Keep the daily scheduled push without `--deploy`, so it does not draw a marker every day.

The release is resolved from `release` in `excubia.json`, `EXCUBIA_RELEASE`, then `GITHUB_SHA`, `CI_COMMIT_SHA`, `VERCEL_GIT_COMMIT_SHA`, `FORGE_DEPLOY_COMMIT`, `LARAVEL_CLOUD_COMMIT`; the standalone CLI falls back to the commit in the project's `.git`. Runtime and exception batches carry the same `release`, so set `EXCUBIA_RELEASE` (or the platform variable) where the app runs too. Details: [release identifier](./configuration.md#release-identifier).

## Scheduled tasks

`php artisan excubia:push` adds `schedule` to the report (#146): every scheduled event of the app, with its name, cron `expression`, `timezone`, the `withoutOverlapping`, `onOneServer` and `runsInMaintenanceMode` flags, the `environments` it is limited to (empty means all), a stable `taskId` and `lateAfterMinutes`, the grace from `checks.laravel-scheduler-heartbeat.lateAfterMinutes` in your `excubia.json`. With [runtime monitoring](./runtime-monitoring.md) on, each `scheduledTask` aggregate carries the same `taskId`, so the app can flag a task that never ran, ran late or failed:

- a due time of an entry, in its timezone, with no run of that `taskId` within the entry's `lateAfterMinutes` (default `5`) is late, and missed once the next due time has passed;
- a run with `outcome` `failed` is a failure, and `skipped` is a run the scheduler skipped (overlap, `onOneServer`, maintenance mode or a filter);
- an entry limited to `environments` that do not include the app's environment, or that does not run in maintenance mode while the app is down, is not expected to run.

The standalone `vendor/bin/excubia push` cannot boot the app and sends no `schedule`. Push the report again after a deploy so the inventory follows schedule changes.

## Stale projects

The app marks a project stale when no report arrives within a window you configure in the app. A stale project usually means the scheduler stopped or the token was revoked, so keep the daily scheduled push even if you also push on deploy.

## What is sent

`POST {url}/api/v1/reports` with `Authorization: Bearer <token>`, over TLS with the same timeouts (connect 5 s, total 15 s) and limited retries as the data sources. Runtime and exception batches go to `/api/v1/runtime` and `/api/v1/exceptions`. An excubia-app from before `/api/v1` answers `404` there; Excubia then sends the same envelope once to the old path (`/api/reports`, `/api/runtime`, `/api/exceptions`), so you can upgrade the package and the app in either order. The body is an envelope:

```json
{
  "protocolVersion": 1,
  "batchId": "5b0d2c9e-7a51-4f0e-9a43-2f3f0f2a6c11",
  "sentAt": "2026-11-03T06:00:00Z",
  "report": { "schemaVersion": 1, "...": "the JSON report" }
}
```

- `batchId` is a new UUID per run, kept across HTTP retries, so a retried send is stored once.
- `report` is the same document as `--format=json` ([`docs/report-schema.json`](../report-schema.json)): package names and versions, runtime versions and findings, with `generatedAt`, `excubiaVersion`, `release`, `deployedAt` (`--deploy` only) and `environment` (the Laravel `app.env`, Artisan commands only) when set, `project` (each runtime's version, endoflife.date cycle and support end dates, present on every report so the EOL calendar covers healthy projects) and the per-finding `fingerprint` and `details` the app uses for its fleet views. Envelope schema: [`docs/push-schema.json`](../push-schema.json).
- The token is never printed, cached or written to a report.

Full list per feature: [privacy](./privacy.md).
