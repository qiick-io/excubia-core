<?php

declare(strict_types=1);

use Qiick\Excubia\Data\LockedPackageData;
use Qiick\Excubia\Parsers\PnpmLockParser;

/**
 * Parses a pnpm lockfile of the given major from its `packages` lines and
 * returns name, version, development flag and privacy per package.
 *
 * @return list<array{string, string, bool, bool}>
 */
function pnpmLockRows(string $lockfileVersion, string $packagesYaml, ?string $npmrcContents = null): array
{
    $contents = "lockfileVersion: '".$lockfileVersion."'\n\npackages:\n\n".$packagesYaml;
    $packages = (new PnpmLockParser)->parse($contents, $npmrcContents, []);

    return array_map(static fn (LockedPackageData $package): array => [$package->name, $package->version, $package->isDevelopmentDependency, $package->isPrivate], $packages);
}

it('reads pnpm 9 keys with peer suffixes, keeps the first copy and skips entries without a name', function () {
    $yaml = <<<'YAML'
          react-dom@18.2.0(react@18.2.0):
            resolution: {integrity: sha512-a}
            dev: true

          react-dom@18.2.0(react@17.0.2):
            resolution: {integrity: sha512-a}

          '@s/b@12.0.0':
            resolution: {integrity: sha512-b}

          '@s/b1@2.0.0':
            resolution: {integrity: sha512-c}

          lodash@4.17.21:
            resolution: {integrity: sha512-d}

          lodash@4.17.20:
            resolution: {integrity: sha512-e}

          123:
            resolution: {integrity: sha512-f}

          versioned-without-name:
            version: 1.0.0

          named-empty@1.0.0:
            name: ''
            resolution: {integrity: sha512-g}

        YAML;

    expect(pnpmLockRows('9.0', $yaml))->toBe([
        ['react-dom', '18.2.0', true, false],
        ['@s/b', '12.0.0', false, false],
        ['@s/b1', '2.0.0', false, false],
        ['lodash', '4.17.21', false, false],
        ['lodash', '4.17.20', false, false],
    ]);
});

it('reads pnpm 6 registry keys only when they start with a slash', function () {
    $yaml = <<<'YAML'
          /a@1.0.0:
            resolution: {integrity: sha512-a}

          file:local@1.0.0:
            resolution: {directory: local, type: directory}

        YAML;

    expect(pnpmLockRows('6.0', $yaml))->toBe([['a', '1.0.0', false, false]]);
});

it('treats every non-registry resolution as private', function () {
    $yaml = <<<'YAML'
          public@1.0.0:
            resolution: {integrity: sha512-a}

          no-resolution@1.0.0:
            dev: false

          from-directory@1.0.0:
            resolution: {directory: ../local}

          from-repo@1.0.0:
            resolution: {repo: 'https://github.com/acme/x'}

          from-commit@1.0.0:
            resolution: {commit: abc123}

          typed@1.0.0:
            resolution: {type: git}

          from-path@1.0.0:
            resolution: {path: ../local}

          private-tarball@1.0.0:
            resolution: {tarball: 'https://npm.acme.test/private-tarball.tgz'}

        YAML;

    expect(array_column(pnpmLockRows('9.0', $yaml), 3, 0))->toBe([
        'public' => false,
        'no-resolution' => true,
        'from-directory' => true,
        'from-repo' => true,
        'from-commit' => true,
        'typed' => true,
        'from-path' => true,
        'private-tarball' => true,
    ]);
});

it('reads private registry scopes from .npmrc', function () {
    $yaml = <<<'YAML'
          '@acme/tools@1.0.0':
            resolution: {integrity: sha512-a}

          lodash@4.17.21:
            resolution: {integrity: sha512-b}

        YAML;
    $npmrc = "registry=\"https://registry.npmjs.org/\"\n@Acme:registry=https://npm.acme.test/\n";

    expect(array_column(pnpmLockRows('9.0', $yaml, $npmrc), 3, 0))->toBe(['@acme/tools' => true, 'lodash' => false]);
});
