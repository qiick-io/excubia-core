### Changed

- **Push endpoints.** Reports, runtime batches and exception batches are sent to `/api/v1/reports`, `/api/v1/runtime` and `/api/v1/exceptions` instead of `/api/reports`, `/api/runtime` and `/api/exceptions` (decision of 2026-12-27). The envelope, payloads and `protocolVersion` 1 are unchanged. When excubia-app answers `404` on a `/api/v1` path, Excubia sends the same envelope once to the old path with the same `batchId`, so an excubia-app from before `/api/v1` keeps working. See [docs/CONTRACTS.md](docs/CONTRACTS.md#push-protocol).

### Upgrade notes

- Package and app can be upgraded in either order. With an excubia-app from before `/api/v1`, each push makes one extra request until the app is upgraded. excubia-app keeps the old paths as deprecated aliases until 2.0, and Excubia drops the fallback in 2.0. Allow the `/api/v1/` paths in any firewall or proxy rule that lists the old ones. See [docs/guides/upgrading.md](docs/guides/upgrading.md#push-endpoints-under-apiv1).
