### Security

- **Masking and parsing hardening.** Exception messages now mask PEM blocks, secrets after a key word and a space, URL-encoded `=` and `@`, non-ASCII emails, quoted hosts and `host:port` forms. SQL masking walks quotes left to right, and also replaces comments and exponent numbers. Cache key prefixes keep only the first segment. A future cache timestamp is ignored, a configured cache directory must stay inside the project, oversized project files and HTTP bodies are refused, deep YAML is refused, a `privacy.skipPackages` glob that cannot be evaluated skips the package, and GET redirects are checked against the HTTPS-only rule.

### Upgrade notes

- Keep `cache.directory` inside the project. Runtime cache aggregates that used a whole key such as `laravel_sessions` now report the first segment (`laravel`).
