# Security Policy

## Supported versions

Security fixes follow the support policy in [`docs/VERSIONING.md`](docs/VERSIONING.md).

| Version | Security fixes |
| --- | --- |
| Current stable major, latest minor | Yes. Upgrade within the current major for all fixes. |
| Previous stable major, latest minor | For six months after the next major ships, or until security support ends for the newest Laravel version it supports, whichever comes first. |
| Older stable majors and superseded minors | Upgrade to a supported version. |
| Latest pre-release | Fixes ship in a subsequent pre-release. |
| Older pre-releases and `develop` builds | Upgrade to the latest pre-release or a supported stable release. |
| Latest `0.x` minor | Yes, until `1.0.0` is released. |
| Older `0.x` minors | No. |

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting ("Report a vulnerability" on the Security tab of `qiick-io/excubia-core`). We aim to acknowledge reports within 72 hours.

For exploitable vulnerabilities of moderate severity or higher in released versions, we prepare the fix in a temporary private fork, request a CVE through GitHub and publish the advisory when the fix ships. Low-severity findings and hardening use public pull requests. Security fixes are free, and the [changelog](CHANGELOG.md) records them.

Excubia sends only package names and versions to public data sources and never transmits file contents, secrets or `.env` values. The only other destination is your own `excubia-app`, through the opt-in push, runtime monitoring and exception capture. Reports showing otherwise are treated as critical.

## Security model

[`docs/SECURITY-MODEL.md`](docs/SECURITY-MODEL.md) lists every data path (public data sources, response cache, push, runtime and exception buffers, health endpoint, GitHub Action): what is sent or stored, where it goes, the controls, how to turn it off, the threats considered and the known residual risks.
