### Fixed

- **Scheduled task outcome on Laravel Cloud.** A scheduled Artisan command that exits non-zero, such as a failing `excubia:push`, is now recorded as `failed`. Laravel Cloud pipes foreground tasks through `tee`, so Laravel read exit code 0 and the run counted as `finished` with no error. On Laravel Cloud the task process now writes its exit code to a file under `storage/excubia/tasks/` that the scheduler reads back ([runtime monitoring](docs/guides/runtime-monitoring.md)). An `exec()` task on Laravel Cloud still counts as `finished`.
