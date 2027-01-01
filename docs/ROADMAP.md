# Excubia — Roadmap

Through v1.0.0, updated 2026-12-20. Sources of truth:
- [`docs/SPEC.md`](SPEC.md): decisions D1–D20, push protocol in section 13.
- [`docs/ARCHITECTURE.md`](ARCHITECTURE.md).
- [`docs/CONTRACTS.md`](CONTRACTS.md): the public contracts frozen for 1.0.

Issues labelled `needs-decision` are proposals, not approved work, even when they carry a milestone.

Both repositories are planned on one board, the [Excubia project](https://github.com/orgs/qiick-io/projects/2).

## Milestones: one beta at a time

Core and excubia-app both work toward a single milestone, **v1.0.0-beta.1**, with no intermediate versions. The v0.2.0–v0.6.0 milestones are closed and their work is part of the beta.

**1.0.0-beta.1** is the first version that:
- is **feature-complete for 1.0**: push, SARIF and the GitHub Action, health endpoint, posture checks, runtime aggregates, exception capture, structured report details for excubia-app;
- has **frozen public contracts** (#76, `docs/CONTRACTS.md`).

After the beta, every change to the frozen contracts must be backwards compatible.

**1.0.0-beta.1 is released** (pre-release, 2026-11-05). Further betas add the features competitors already have (D20), additively only: new check ids, optional fields, new config keys and options.

| Milestone | Core | excubia-app |
| --- | --- | --- |
| v0.1.x (released) | CLI, nine checks, config, cache, renderers | — |
| **v1.0.0-beta.1** | Done: push #72, SARIF #10, GitHub Action #11, health endpoint #74, posture checks #73, runtime aggregates #75, exception capture #77, `--strict` #15, report details #92 and #123, privacy `skipPackages` #108, contract freeze #76, security review #82, Laravel 12–13 matrix #83, versioning policy #84, user documentation #85, coverage gate #86. Open: beta release checklist #87. | Runs against the beta: report push, runtime and exception ingest, alerts, findings views, self-monitoring, beta checklist (excubia-app milestone v1.0.0-beta.1) |
| **v1.0.0-beta.2** | Done: #129 release identifier and deploy markers, #130 more production posture checks, #131 infrastructure checks (database, cache, storage, disk, queue backlog, platform requirements), #132 memory / queue-wait / cache / mail / notification / log-level aggregates, #133 PHP deprecation counts, #134 dependency license inventory, #13 `env-example-sync`, #21 `yarn.lock` and `pnpm-lock.yaml`; also shipped in the beta.2 tag (first planned as beta.3): #146 scheduled task inventory (missed-run detection in the app), #147 latency histograms (p50/p95/p99), #148 N+1 duplicate queries, #149 server CPU/memory/disk (+ #162 `EXCUBIA_SERVER_NAME`), #150 outdated Composer dependencies, #151 queue workers and Horizon, #152 Artisan command runs, #153 outdated npm dependencies, #169 database connection count and size, #170 Redis memory usage, #171 backups, #172 OPcache and production php.ini, #173 cgroup limits for server metrics, #174 log channel on `logLevel`, #176 npm outdated and license steps in the upgrade plan | Shows the new data (issues opened there for each); schedule monitoring (excubia-app#110), runtime cards (excubia-app#107) |
| **v1.0.0-beta.3** | Done: #175 mail failures without exception capture, #188 `health` runtime type for minute-level alerts, #187 every check id listed in `docs/CONTRACTS.md`, #191 version labels | — |
| **v1.0.0-beta.4** | Done: #198 Laravel AI SDK usage (`ai`, `aiTool`) and #201 classification, #203 app environment in reports, #204 license kind, #205 scheduler heartbeat key in CONTRACTS, #197 no banner with machine formats, #202 benchmark test, #199 official Laravel packages: #213 Octane, #215 Reverb, #217 Cashier, #219 Sanctum/Passport and `auth`, #221 Scout, #225 Pennant (Socialite #224 and Horizon #227 not planned) | AI usage and cost (excubia-app#129), cards for Octane, Reverb, billing, auth, Scout, Pennant (excubia-app#168, #175, #178, #180, #184, #189) |
| **v1.0.0-rc.1** | Fixes only (feature freeze, #233), contracts unchanged since beta.4. Done: #249 split a push on 413 and 512 KB batches, #241 exception capture behind decorating handlers, #256 429 with a long `Retry-After`, #250 forward compatibility rules in CONTRACTS, #235 dist archive without dev files, #230 and #248 deterministic tests. Open: rc.1 release checklist #234 | Fixes only; dogfooding (excubia-app#197) |
| **v1.0.0-rc.2** | One additive report change after rc.1, which #88 requires a pre-release for: #276 structured upgrade plan steps (optional `kind`, `targetMajor`, `packages`; `schemaVersion` stays 1). Fix: #273 in-app reports carry the running PHP version, not the `composer.json` lower bound | Dogfooding continues on rc.2 (excubia-app#197); the upgrade plan timeline (excubia-app#333) can render the new steps |
| **v1.0.0-rc.3** | Fixes only, contracts unchanged in shape. #327 unnamed routes recorded as their URI template (value of the `route` dimension; no field added), #293 PHP 8.4 required, #315 and #313 check fixes, #311 minified Packagist metadata, dependency and CI updates. | — |
| **v1.0.0-rc.4** | #336 push endpoints under `/api/v1/` (legacy path tried once on `404`), #335 the optional `schedule` config key (heartbeat and runtime push every 15 minutes by default): an additive key during the freeze, shipped in an RC as #88 requires. Fix: #337 scheduled task outcome on Laravel Cloud | — |
| **v1.0.0-rc.5** | #345 Laravel integration API (local reports, runtime types, collectors, drain into storage callbacks), additive. Fix: #344 fixture lockfiles excluded from dependency scans | — |
| **v1.0.0-rc.6** | #349 telemetry option preflight (`LocalTelemetryService::validateOptions()`), additive | — |
| **v1.0.0-rc.7** | Security hardening published as GitHub security advisories (push destinations, exception masking, report text), PHP API marked internal, mutation testing in CI | — |
| **v1.0.0-rc.8** | #366 filesystem paths masked in exception messages | — |
| **v1.0.0-rc.9** | #370 pre-stable hardening: plain error output, cache index matching without case, SHA-256 index names, two more exception masks; docs on the PHP 8.4 floor | — |
| **v1.0.0-rc.10** | #375 caps cache lifetime at 30 days, #377 cleans up Laravel Cloud scheduler exit-code files on failure | — |
| v1.0.0 — stable | #88 release checklist: no contract change since the beta, feedback triaged | Stable app |
| v1.1.0 | Planned, additive: #243 sampled request traces (`trace`), #244 log entries (`logEntry`), #245 pseudonymous user counts (`users`), and opt-in personal data levels. Design (draft): [`docs/design/1.1-traces-logs-users.md`](design/1.1-traces-logs-users.md) | Traces viewer, log entries viewer, affected users (excubia-app#230, #231, #232) |

## Feature freeze: from 1.0.0-beta.4 to 1.0.0

From v1.0.0-beta.4 on, excubia-core takes **fixes only** until 1.0.0 (#233):

- No new check ids, runtime types, `excubia.json` config keys, CLI or Artisan options, or report, push, runtime or exception schema fields. The contracts in [`docs/CONTRACTS.md`](CONTRACTS.md) stay exactly as beta.4 shipped them.
- Allowed: bug fixes, security fixes, performance, tests, documentation and packaging that change no contract.
- New feature issues go to the **v1.1.0** milestone (or Later), not to v1.0.0-rc.1 or v1.0.0.
- If a contract change turns out to be needed before 1.0.0, it ships in a new beta or rc first, as the 1.0.0 release checklist (#88) requires: no contract change since the last pre-release.

## Decisions needed before the beta

These change public contracts, so they were decided before #76 froze them (`docs/CONTRACTS.md`):

| Issue | Question | Decision |
| --- | --- | --- |
| #73 | Configuration posture checks through Artisan: new check ids in 1.0, or 1.x? | In 1.0 (PR #100): six `laravel-*` check ids |
| #15 | `--strict` for data-source failures: changes exit-code behaviour, so in 1.0 or never as a breaking change | In 1.0 (PR #97): opt-in `--strict` / `strict`, exit `3` |
| #92 | Structured `project` and finding `details` in the report JSON for excubia-app: which fields, and whether `schemaVersion` stays 1 | In 1.0: optional `generatedAt`, `excubiaVersion`, `project`, finding `fingerprint` and `details`; `schemaVersion` stays `1` |

## No milestone

These do not block 1.0 and can land in 1.x as additive features:

| Issue | Status |
| --- | --- |
| #7, #8, #9 | Web scanner, postponed (D14) |
| #12 | Opt-in AI summary with the user's own key, `needs-decision` |
| #14 | Proposed check `qiick-recommendations`, `needs-decision` |
| #16–#19 | GitHub App, PR comments, scheduled multi-repo monitoring, badges, `needs-decision` |

#20 (Phase B) is approved (D15) and tracked through #72, #74, #75 and #77.

## Not in this roadmap

- Permanent non-goals in SPEC section 2: paid features, qiick Cloud, writes or auto-fix in the scanned project, source-code analysis.
- Uptime and external probes (Phase B connectors): not planned before 1.0.0.
- Releases, tags and Packagist publishing stay human steps (`.cursor/rules/no-auto-release.mdc`).
