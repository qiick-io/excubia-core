### Changed

- **Cache lifetime.** `cache.ttlHours` in `excubia.json` accepts at most `720` (30 days); a larger value is a configuration error. The default of `24` is unchanged.

### Upgrade notes

- Configs with `cache.ttlHours` above 720 must lower the value. See [UPGRADING.md](UPGRADING.md#unreleased).
