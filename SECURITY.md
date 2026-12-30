# Security Policy

## Supported versions

Security fixes follow the support policy in [`docs/VERSIONING.md`](docs/VERSIONING.md).

| Version | Security fixes | Supported until |
| --- | --- | --- |
| Current stable major, latest minor (from `1.0.0`) | Yes, as a patch release. | Up to six months after the next major version ships, subject to the Laravel support cap below |
| Latest `0.x` minor | Fixes ship in the latest minor. | Release of `1.0.0` |
| Latest pre-release | Fixes ship in the next pre-release or stable release. | No separate support period |
| Older stable majors, superseded minors and pre-releases, and `develop` builds | Upgrade to the latest pre-release or a supported stable release. | Ended |

<!-- When a new stable major supersedes a major from 1.x onward, add a row for the previous one with "Yes, security fixes only" and its end date (YYYY-MM-DD). -->

The current major gets every fix. When the next major ships, the previous
major gets security fixes only for six months, capped by the end of
[security support](https://laravel.com/docs/releases#support-policy) for the
newest Laravel version it supports. The table then gives that end as a
calendar date.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting ("Report a vulnerability" on the Security tab of `qiick-io/excubia-core`). We aim to acknowledge reports within 72 hours.

Excubia sends only package names and versions to public data sources and never transmits file contents, secrets or `.env` values. The only other destination is your own `excubia-app`, through the opt-in push, runtime monitoring and exception capture. Reports showing otherwise are treated as critical.

## Security updates

For exploitable vulnerabilities of moderate severity or higher in released
versions, we prepare the fix in a temporary private fork and ship it free of
charge as a separate patch release on every supported line. The
[changelog](CHANGELOG.md) records the fix under **Security**. Every published
GitHub security advisory carries a CVE ID requested through GitHub before
publication. Low-severity findings and hardening use public pull requests.
Watch GitHub releases and security advisories, or enable Dependabot alerts
for applications that install the package.

The release workflow attaches a CycloneDX SBOM and a source archive with
build provenance, verifiable with `gh attestation verify`.

## Security model

[`docs/SECURITY-MODEL.md`](docs/SECURITY-MODEL.md) lists every data path (public data sources, response cache, push, runtime and exception buffers, health endpoint, GitHub Action): what is sent or stored, where it goes, the controls, how to turn it off, the threats considered and the known residual risks.
