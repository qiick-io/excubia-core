### Added

- **Laravel telemetry integration.** Validate local telemetry options before draining with `LocalTelemetryService::validateOptions()`. Bind test doubles for host sampling through the public `DiskSpaceContract` and `ServerResourcesContract`.
