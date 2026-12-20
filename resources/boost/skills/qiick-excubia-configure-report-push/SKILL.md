---
name: qiick-excubia-configure-report-push
description: Configure a Laravel project to push Excubia reports with Qiick Excubia Core.
---

# Configure a Laravel project to push Excubia reports

1. Register the project in the application's self-hosted Excubia dashboard and obtain its project push token through the dashboard.
2. Set `EXCUBIA_APP_URL` and `EXCUBIA_APP_TOKEN` in the real environment of the scheduler and deploy processes. Use an HTTPS URL for the dashboard.
3. Run `php artisan excubia:check` locally to inspect findings. When authorised to send a report, run `php artisan excubia:push` and check for the returned batch ID in the dashboard.
4. Schedule `Schedule::command('excubia:push')->daily()` in the application's scheduler. Use `php artisan excubia:push --deploy` only in the post-deploy step.
5. Distinguish a failed configuration from refused delivery using the command's exit codes. Keep tokens out of diagnostics and validate the sender against a fake HTTP receiver in tests.
