<?php

declare(strict_types=1);

use Qiick\Excubia\Data\LockedPackageData;
use Qiick\Excubia\Parsers\PackageLockParser;

/**
 * @param  array<int|string, mixed>  $packages
 * @return list<LockedPackageData>
 */
function packageLockPackages(array $packages): array
{
    return (new PackageLockParser)->parse(['lockfileVersion' => 3, 'packages' => $packages], ['direct']);
}

it('reads installed packages and skips the root, unnamed paths and versionless entries', function () {
    $packages = packageLockPackages([
        '' => ['name' => 'root-app', 'version' => '1.0.0'],
        '5' => ['name' => 'numeric-path', 'version' => '1.0.0'],
        'node_modules/no-version' => ['version' => ''],
        'node_modules/named-from-path' => ['name' => '', 'version' => '2.0.0', 'resolved' => 'https://registry.npmjs.org/named-from-path/-/named-from-path-2.0.0.tgz'],
        'packages/workspace' => ['version' => '0.1.0'],
        'node_modules/' => ['version' => '0.0.1'],
        'node_modules/direct' => ['version' => '3.0.0', 'devOptional' => true, 'resolved' => 'https://Registry.YarnPkg.com/direct/-/direct-3.0.0.tgz'],
        'node_modules/linked' => ['version' => '1.0.0', 'link' => true, 'resolved' => 'https://registry.npmjs.org/linked/-/linked-1.0.0.tgz'],
    ]);

    expect(array_map(static fn (LockedPackageData $package): array => [$package->name, $package->version, $package->isDirectDependency, $package->isDevelopmentDependency, $package->isPrivate], $packages))->toBe([
        ['named-from-path', '2.0.0', false, false, false],
        ['direct', '3.0.0', true, true, false],
        ['linked', '1.0.0', false, false, true],
    ]);
});

it('splits a specifier at the version separator after an optional scope', function (string $specifier, ?array $nameAndReference) {
    expect(PackageLockParser::nameAndReference($specifier))->toBe($nameAndReference);
})->with([
    'plain' => ['lodash@4.17.21', ['lodash', '4.17.21']],
    'scoped' => ['@types/node@20.0.0', ['@types/node', '20.0.0']],
    'separator right after the scope sign' => ['@@1.0.0', ['@', '1.0.0']],
    'no version' => ['lodash', null],
]);

it('matches a private registry scope in any case', function () {
    expect(PackageLockParser::isServedByPrivateRegistry('@Acme/tools', ['@acme']))->toBeTrue()
        ->and(PackageLockParser::isServedByPrivateRegistry('@other/tools', ['@acme']))->toBeFalse();
});
