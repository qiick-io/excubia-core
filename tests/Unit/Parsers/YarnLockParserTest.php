<?php

declare(strict_types=1);

use Qiick\Excubia\Data\LockedPackageData;
use Qiick\Excubia\Parsers\YarnLockParser;

/**
 * @return list<array{string, string, bool}>
 */
function yarnLockRows(string $contents, ?string $yarnrcContents = null): array
{
    return array_map(
        static fn (LockedPackageData $package): array => [$package->name, $package->version, $package->isPrivate],
        (new YarnLockParser)->parse($contents, $yarnrcContents, []),
    );
}

const YARN_CLASSIC_RESOLVED = 'resolved "https://registry.yarnpkg.com/x/-/x-1.0.0.tgz"';

it('reads classic entries around blank, tab and comment lines', function () {
    $contents = "# yarn lockfile v1\n\t\n\t# indented comment\n"
        ."no-separator:\n  version \"1.0.0\"\n\n"
        ."without-version@^1.0.0:\n  ".YARN_CLASSIC_RESOLVED."\n\n"
        ."empty-version@^1.0.0:\n  version \"\"\n\n"
        ."padded@^1.0.0:\n  version \"1.0.0\"    \n  ".YARN_CLASSIC_RESOLVED."\n\n"
        ."unclosed@^1.0.0:\n  version \"2.0.0\n  ".YARN_CLASSIC_RESOLVED."\n\n"
        ."escaped@^1.0.0:\n  version \"3.0.0\\u002b1\"\n  ".YARN_CLASSIC_RESOLVED."\n\n"
        ."trailing-quote@^1.0.0:\n  version 4.0.0\"\n  ".YARN_CLASSIC_RESOLVED."\n\n"
        ."padded-plain@^1.0.0:\n  version 5.0.0   \n  ".YARN_CLASSIC_RESOLVED."\n";

    expect(yarnLockRows($contents))->toBe([
        ['padded', '1.0.0', false],
        ['unclosed', '2.0.0', false],
        ['escaped', '3.0.0+1', false],
        ['trailing-quote', '4.0.0"', false],
        ['padded-plain', '5.0.0', false],
    ]);
});

/**
 * A Yarn Berry lockfile with one public npm package per scope given.
 *
 * @param  list<string>  $names
 */
function yarnBerryLockfile(array $names, string $extraEntries = ''): string
{
    $contents = "__metadata:\n  version: 8\n  cacheKey: 10c0\n\n";

    foreach ($names as $name) {
        $contents .= '"'.$name."@npm:^1.0.0\":\n  version: 1.0.0\n  resolution: \"".$name."@npm:1.0.0\"\n\n";
    }

    return $contents.$extraEntries;
}

it('skips Berry entries without a resolution name or a version', function () {
    $extra = "\"broken@npm:^1.0.0\":\n  version: 1.0.0\n  resolution: \"no-separator\"\n\n"
        ."\"empty@npm:^1.0.0\":\n  version: ''\n  resolution: \"empty@npm:1.0.0\"\n\n";

    expect(yarnLockRows(yarnBerryLockfile(['lodash'], $extra)))->toBe([['lodash', '1.0.0', false]]);
});

it('reads private registry scopes from .yarnrc.yml', function (string $yarnrc, array $privateNames) {
    $rows = yarnLockRows(yarnBerryLockfile(['@acme/tools', '@other/tools', 'lodash']), $yarnrc);

    expect(array_keys(array_filter(array_column($rows, 2, 0))))->toBe($privateNames);
})->with([
    'quoted public default registry' => ["npmRegistryServer: \"https://registry.npmjs.org\"\n", []],
    'plain public default registry' => ["npmRegistryServer: https://registry.yarnpkg.com\n", []],
    'private default registry' => ["npmRegistryServer: https://npm.acme.test\n", ['@acme/tools', '@other/tools', 'lodash']],
    'two scopes across blank, tab and comment lines' => [
        "packageExtensions:\n  foo: bar\nnpmScopes:\n\n\t\n# comment\n\t# indented comment\n  Acme:\n    npmRegistryServer: https://npm.acme.test\n  other:\n    npmRegistryServer: https://npm.other.test\n",
        ['@acme/tools', '@other/tools'],
    ],
    'a scope on a public registry' => ["npmScopes:\n  acme:\n    npmRegistryServer: https://registry.npmjs.org\n", []],
    'a server at the scope indent' => ["npmScopes:\n  acme:\n  npmRegistryServer: https://npm.acme.test\n  stray-line\n  other:\n    npmRegistryServer: https://npm.other.test\n", ['@other/tools']],
    'indented lines outside npmScopes' => ["  acme:\n    npmRegistryServer: https://npm.acme.test\n", []],
]);
