## Qiick Excubia Core

Local dependency and support checks, Laravel posture checks and opt-in reporting to self-hosted Excubia. Use `composer require --dev qiick/excubia-core` for local checks. Use `composer require qiick/excubia-core` if the deployed app runs checks, scheduled pushes, monitoring, exception capture or health endpoints.

- Use `php artisan excubia:check` for Laravel posture checks. The standalone `vendor/bin/excubia check` does not boot the application.
- Keep report and runtime integrations opt-in. Set `EXCUBIA_APP_TOKEN` in the process environment and keep it out of `excubia.json`, logs and Git.
- Send reports only to the configured HTTPS Excubia dashboard. Plain HTTP is allowed only on loopback.
- Use `--deploy` only for a post-deploy push. Leave it off scheduled reports and use `--strict` when incomplete source data must prevent a push.
