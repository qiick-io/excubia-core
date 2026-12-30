<?php

declare(strict_types=1);

use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Parsers\ComposerJsonParser;

it('leaves platform requirements out of the direct package names', function () {
    $parsed = (new ComposerJsonParser)->parse([
        'require' => [
            'php' => '^8.2',
            'ext-json' => '*',
            'composer-runtime-api' => '^2.2',
            'composer-plugin-api' => '^2.0',
            'vendor/package' => '^1.0',
            'vendor/ext-helper' => '^1.0',
        ],
        'require-dev' => ['ext-xdebug' => '*', 'pestphp/pest' => '^4.0'],
    ]);

    expect($parsed)->toBe([
        'platformPhpVersion' => null,
        'phpConstraint' => '^8.2',
        'directPackageNames' => ['vendor/package', 'vendor/ext-helper'],
        'directDevelopmentPackageNames' => ['pestphp/pest'],
    ]);
});

it('reads no platform PHP version when config.platform or its php entry is missing', function (array $config) {
    expect((new ComposerJsonParser)->parse(['config' => $config])['platformPhpVersion'])->toBeNull();
})->with([
    'no platform' => [['sort-packages' => true]],
    'no php entry' => [['platform' => ['ext-intl' => '1.0.0']]],
]);

it('rejects malformed composer.json sections with a message naming the key', function (array $document, string $message) {
    expect(fn () => (new ComposerJsonParser)->parse($document))->toThrow(InvalidConfigurationException::class, $message);
})->with([
    'empty platform php' => [['config' => ['platform' => ['php' => '']]], 'composer.json config.platform.php must be a version string.'],
    'numeric platform php' => [['config' => ['platform' => ['php' => 8]]], 'composer.json config.platform.php must be a version string.'],
    'require-dev string' => [['require-dev' => 'vendor/package'], 'composer.json require-dev must be an object.'],
    'require list' => [['require' => ['vendor/package']], 'composer.json require entries must be package constraints.'],
    'empty constraint' => [['require-dev' => ['vendor/package' => '']], 'composer.json require-dev entries must be package constraints.'],
]);
