### Security

- **Error output.** Error and warning messages are written as plain text without terminal control characters, so text from the scanned project's configuration cannot change how the terminal or CI log displays them. This also covers the error messages of `excubia:push-runtime`.
- **Response cache.** A cache entry counts as tracked by the scanned repository when its name differs from the git index only in case or Unicode normalisation, so it is not read on case-insensitive file systems.
- **Exception masking.** Long URL path segments of letters, digits, `-` and `_` (as in webhook and bot URLs) and `pw=` values are masked.

### Fixed

- **Response cache in SHA-256 repositories.** An untracked cache entry inside a git repository that uses SHA-256 object ids is read again.

### Changed

- **Documentation.** The docs state the PHP 8.4 floor everywhere, the roadmap lists rc.4 to rc.8, and `SECURITY.md` says CVE IDs are added to an advisory once GitHub assigns them.
