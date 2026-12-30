<?php

declare(strict_types=1);

use Qiick\Excubia\Data\PlatformRequirementData;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Parsers\ComposerLockParser;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function composerLockPackage(string $name, array $overrides = []): array
{
    return ['name' => $name, 'version' => '1.0.0', 'notification-url' => 'https://packagist.org/downloads/', ...$overrides];
}

it('reads platform requirements, provided and replaced names and overrides', function () {
    $parsed = (new ComposerLockParser)->parse([
        'packages' => [composerLockPackage('symfony/polyfill', [
            'require' => ['php' => '>=7.2'],
            'provide' => ['ext-mbstring' => '*'],
            'replace' => ['ext-ctype' => '*', 'symfony/polyfill-ctype' => 'self.version'],
        ])],
        'packages-dev' => [composerLockPackage('acme/debugger', ['require' => ['ext-xdebug' => '*']])],
        'platform' => ['0' => '*', 'lib-icu' => '*', 'php' => '^8.2'],
        'platform-dev' => ['ext-pcov' => '*'],
        'platform-overrides' => ['php' => '8.2.0'],
    ], []);

    expect($parsed['platformRequirements'])->toEqual([
        new PlatformRequirementData('php', '^8.2', PlatformRequirementData::ROOT_PACKAGE, false),
        new PlatformRequirementData('ext-pcov', '*', PlatformRequirementData::ROOT_PACKAGE, true),
        new PlatformRequirementData('php', '>=7.2', 'symfony/polyfill', false),
        new PlatformRequirementData('ext-xdebug', '*', 'acme/debugger', true),
    ])
        ->and($parsed['providedPlatformNames'])->toBe(['ext-mbstring', 'ext-ctype'])
        ->and($parsed['platformOverrideNames'])->toBe(['php'])
        ->and($parsed['platformPhpVersion'])->toBe('^8.2');
});

it('treats path and artifact packages as private even with a Packagist notification url', function (string $distType) {
    $parsed = (new ComposerLockParser)->parse(['packages' => [composerLockPackage('acme/local', ['dist' => ['type' => $distType]])]], []);

    expect($parsed['packages'][0]->isPrivate)->toBeTrue();
})->with(['path', 'artifact']);

it('reads no platform PHP version when the lock platform has none', function () {
    expect((new ComposerLockParser)->parse(['platform' => ['ext-json' => '*']], [])['platformPhpVersion'])->toBeNull();
});

it('rejects malformed composer.lock entries', function (array $document, string $message) {
    expect(fn () => (new ComposerLockParser)->parse($document, []))->toThrow(InvalidConfigurationException::class, $message);
})->with([
    'packages as a map' => [['packages' => ['acme/a' => composerLockPackage('acme/a')]], 'composer.lock packages must be a list.'],
    'empty name' => [['packages' => [composerLockPackage('')]], 'composer.lock package entries need a name and a version.'],
    'numeric name' => [['packages' => [['name' => 7, 'version' => '1.0.0']]], 'composer.lock package entries need a name and a version.'],
    'empty version' => [['packages' => [composerLockPackage('acme/a', ['version' => ''])]], 'composer.lock package entries need a name and a version.'],
    'numeric version' => [['packages' => [composerLockPackage('acme/a', ['version' => 1])]], 'composer.lock package entries need a name and a version.'],
    'empty platform php' => [['platform' => ['php' => '']], 'composer.lock platform.php must be a version string.'],
    'numeric platform php' => [['platform' => ['php' => 8]], 'composer.lock platform.php must be a version string.'],
]);
