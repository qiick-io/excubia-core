# Contributing to Excubia

Thanks for helping. The Composer package is `qiick/excubia-core`. Install it with `composer require qiick/excubia-core` (not `--dev`). The command stays `vendor/bin/excubia`. A few rules keep the codebase consistent:

1. Open or pick an issue first. One issue per pull request.
2. Branch from `develop` as `<type>/<issue>-<kebab-slug>` (types: feat, fix, refactor,
   chore, docs, test, perf, ci, build, security).
3. Use Conventional Commits. PR titles follow the same format. Body lines stay
   at or under 100 characters.
4. Open the PR against `develop` with `Closes #N`. PRs are squash-merged. Never
   push to `develop` or `main` directly. Tags and Packagist publishing are release steps.
5. Before pushing run `composer test` (Pest), `composer lint` (Pint) and
   `composer analyse` (PHPStan). The package and its dev tooling require PHP 8.4 or newer.
6. Code style: strict types, explicit role suffixes, readonly `*Data` classes, English docblocks that explain *why*, no abbreviations.
7. Scope is defined by `docs/SPEC.md`. New features start as an issue labelled `needs-decision`. Feature freeze until 1.0.0 (#233): from 1.0.0-beta.4 on, only fixes land; no new check ids, runtime types, config keys or schema fields, and new feature issues go to the v1.1.0 milestone ([`docs/ROADMAP.md`](docs/ROADMAP.md)).
8. Public contracts (report JSON, check ids, exit codes, CLI and Artisan commands and options, `excubia.json` schema and environment variables, push payloads, health endpoint, SARIF rule ids, GitHub Action inputs) are listed in [`docs/VERSIONING.md`](docs/VERSIONING.md). If your PR changes one, tick "Changes a public contract" in the PR template, say what changes in the summary, and update the schema and README and add a `changelog.d/` fragment in the same PR. Removals go through deprecation first.
9. Add a [changelog fragment](changelog.d/README.md) for user-visible changes.
10. Use [Conventional Comments](https://conventionalcomments.org/) in reviews.

## Mutation testing in CI

The mutation check requires at least 95% of mutants to be killed by tests for each PHP source file in `src/` that produces mutants. Pushes to `develop` and `main` run every class. Pull requests also run all classes when a test, dependency, or mutation input changes. For source-only changes, the shards run the changed classes. Example projects in `tests/Fixtures/Projects` remain inputs the tests can read.

Each shard uploads `scores.tsv` with the source path, killed mutants, total mutants and subprocess timeouts, plus its Pest logs. The score uses the exact killed-to-total ratio. Survivors, uncovered mutants and subprocess timeouts count toward the total. A failed unmodified suite or incomplete mutant execution fails the shard.

[`scripts/mutation-declaration-only-files.txt`](scripts/mutation-declaration-only-files.txt) lists the declarations that may produce zero mutants. Every other source file must produce at least one mutant. Mutation ignore annotations are forbidden in `src/`.

[`scripts/mutation-baseline.tsv`](scripts/mutation-baseline.tsv) records temporary per-class exceptions measured when the gate was introduced. Update an entry to the measured ratio when the score improves below 95% and remove it when the score reaches 95%, the class stops producing mutants, or the file is deleted. Once the baseline is on the target branch, CI rejects new entries and lowered scores.

`RuntimeCollectorService` may finish one kill below its baseline when the total matches that baseline and Pest reports exactly one subprocess timeout. The published kill count, floor increases and the 95% threshold all use actual kills.

## Security issues

Report vulnerabilities privately through GitHub as described in [SECURITY.md](SECURITY.md).

## Conduct

Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## Licence

By contributing, you agree to license your contribution under the repository's [licence](LICENSE). File-specific licences are recorded in [REUSE.toml](REUSE.toml).
