<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Qiick\Excubia\Console\CheckCommand;
use Qiick\Excubia\Console\ClearCacheCommand;
use Qiick\Excubia\Enums\ReportFormatEnum;
use Qiick\Excubia\Laravel\ExcubiaCheckCommand;
use Qiick\Excubia\Services\ReleaseService;
use Qiick\Excubia\Tests\Support\FakeHttpClient;
use Symfony\Component\Console\Tester\CommandTester;

function cliCheck(FakeHttpClient $client): CommandTester
{
    return new CommandTester(new CheckCommand($client, new DateTimeImmutable('2026-10-31', new DateTimeZone('UTC'))));
}

function outdatedProject(): string
{
    return dirname(__DIR__).'/Fixtures/Projects/outdated-laravel-10';
}

it('fails a critical php end-of-life finding and can hide the banner', function () {
    $tester = cliCheck(new FakeHttpClient([
        'https://endoflife.date/api/php.json' => [
            ['cycle' => '8.1', 'eol' => '2025-12-31', 'support' => '2023-11-25', 'lts' => false],
            ['cycle' => '8.4', 'eol' => '2028-12-31', 'support' => '2026-12-31', 'lts' => false],
        ],
    ]));
    $exitCode = $tester->execute([
        'path' => outdatedProject(),
        '--only' => 'php-eol',
        '--no-banner' => true,
        '--no-cache' => true,
    ]);

    expect($exitCode)->toBe(1)
        ->and($tester->getDisplay())->toContain('Security support ended')
        ->and($tester->getDisplay())->toContain('Upgrade PHP to 8.4')
        ->and($tester->getDisplay())->not->toContain('Health checks for Laravel apps.');
});

it('returns zero when fail-on is none and writes json to a file', function () {
    $output = sys_get_temp_dir().'/excubia-report-'.bin2hex(random_bytes(4)).'.json';
    $tester = cliCheck(new FakeHttpClient([
        'https://endoflife.date/api/php.json' => [
            ['cycle' => '8.1', 'eol' => '2025-12-31', 'support' => '2023-11-25', 'lts' => false],
        ],
    ]));
    $exitCode = $tester->execute([
        'path' => outdatedProject(),
        '--only' => 'php-eol',
        '--fail-on' => 'none',
        '--format' => 'json',
        '--output' => $output,
        '--no-banner' => true,
        '--no-cache' => true,
    ]);

    expect($exitCode)->toBe(0)
        ->and($tester->getDisplay())->toBe('')
        ->and(file_get_contents($output))->toContain('"schemaVersion": 1');
});

it('renders lockfile names as text and preserves machine report bytes on stdout', function () {
    $packageName = "acme/<info>kit</info>[docs]|\x1b\npre\u{202E}view\u{0085}edi\u{2069}tion";
    $project = temporaryProject([
        'composer.lock' => json_encode([
            'packages' => [['name' => $packageName, 'version' => '1.0.0', 'require' => ['ext-excubia-fixture' => '*']]],
        ], JSON_THROW_ON_ERROR),
    ]);
    $tester = cliCheck(new FakeHttpClient([]));
    $options = [
        'path' => $project,
        '--only' => 'php-platform-requirements',
        '--offline' => true,
        '--no-banner' => true,
        '--fail-on' => 'none',
        '--no-cache' => true,
    ];

    expect($tester->execute($options + ['--format' => 'table'], ['decorated' => true]))->toBe(0);
    $table = str_replace(["\x1b[33m", "\x1b[0m"], '', $tester->getDisplay());
    expect($table)->toContain('acme/<info>kit</info>[docs]| preview edition')
        ->not->toContain("\x1b", "\u{0085}", "\u{202E}", "\u{2069}", "\npreview");

    expect($tester->execute($options + ['--format' => 'markdown']))->toBe(0)
        ->and($tester->getDisplay())->toContain('acme/&lt;info&gt;kit&lt;/info&gt;\[docs\]\| preview edition')
        ->not->toContain('<info>', "\x1b", "\u{0085}", "\u{202E}", "\u{2069}", "\npreview");

    foreach (['json', 'sarif'] as $format) {
        expect($tester->execute($options + ['--format' => $format], ['decorated' => true]))->toBe(0);
        $stdout = $tester->getDisplay();
        $output = $project.'/report.'.$format;

        expect($tester->execute($options + ['--format' => $format, '--output' => $output]))->toBe(0)
            ->and($stdout)->toBe(file_get_contents($output));
    }

    $sarif = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    expect($sarif['runs'][0]['results'][0]['message']['text'])
        ->toContain('acme/&lt;info&gt;kit&lt;/info&gt;\[docs\]| preview edition')
        ->not->toContain('<info>', "\x1b", "\u{0085}", "\u{202E}", "\u{2069}", "\npreview");
});

it('shows the effective scan scope and oldest cached Packagist fetch in human reports', function () {
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $productionFetch = $now->modify('-1 hour');
    $developmentFetch = $now->modify('-2 hours');
    $cacheFiles = [];
    $lockedPackages = [];

    foreach (['acme/widget' => $productionFetch, 'acme/test-helper' => $developmentFetch] as $packageName => $fetchedAt) {
        $url = 'https://repo.packagist.org/p2/'.$packageName.'.json';
        $cacheFiles[hash('sha256', $url).'.json'] = json_encode([
            'storedAt' => $fetchedAt->format(DateTimeImmutable::ATOM),
            'body' => ['packages' => [$packageName => [['version' => '1.0.0', 'require' => ['illuminate/support' => '^14.0']]]]],
        ], JSON_THROW_ON_ERROR);
        $lockedPackages[$packageName] = ['name' => $packageName, 'version' => '1.0.0', 'notification-url' => 'https://packagist.org/downloads/'];
    }

    $projectFiles = [
        '.git/HEAD' => str_repeat('a', 40),
        'composer.json' => '{"require": {"laravel/framework": "^13.0", "acme/widget": "^1.0"}, "require-dev": {"acme/test-helper": "^1.0"}}',
        'composer.lock' => json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v13.44.1'], $lockedPackages['acme/widget']],
            'packages-dev' => [$lockedPackages['acme/test-helper']],
        ], JSON_THROW_ON_ERROR),
        'excubia.json' => json_encode(['cache' => ['directory' => 'cache']], JSON_THROW_ON_ERROR),
    ];

    foreach ($cacheFiles as $cacheFile => $contents) {
        $projectFiles['cache/'.$cacheFile] = $contents;
    }

    $project = temporaryProject($projectFiles);
    $client = new FakeHttpClient([]);
    $tester = cliCheck($client);
    $options = ['path' => $project, '--only' => 'laravel-next-blocker', '--offline' => true, '--no-banner' => true];
    $revision = (new ReleaseService)->gitCommit(dirname(__DIR__, 2))
        ?? InstalledVersions::getReference('qiick/excubia-core')
        ?? 'unknown';

    expect($tester->execute($options))->toBe(0)
        ->and($tester->getDisplay())->toContain('includeDev=true', 'Collector revision '.$revision, 'Next Laravel major 14', 'Oldest Packagist fetch '.$developmentFetch->format('Y-m-d\TH:i:s\Z'));

    expect($tester->execute($options + ['--no-dev' => true, '--format' => 'markdown']))->toBe(0)
        ->and($tester->getDisplay())->toContain('includeDev=false', 'Collector revision '.$revision, 'Next Laravel major 14', 'Oldest Packagist fetch '.$productionFetch->format('Y-m-d\TH:i:s\Z'));

    expect($tester->execute($options + ['--format' => 'json']))->toBe(0)
        ->and($tester->getDisplay())->not->toContain('includeDev', 'collectorRevision', 'oldestPackagistFetch')
        ->and($client->calls)->toBe(0);
});

it('exits 2 for a missing lock, an unknown check, and a bad format', function () {
    $empty = sys_get_temp_dir().'/excubia-empty-'.bin2hex(random_bytes(4));
    mkdir($empty);
    $tester = cliCheck(new FakeHttpClient([]));

    expect($tester->execute(['path' => $empty, '--no-banner' => true], ['capture_stderr_separately' => true]))->toBe(2)
        ->and($tester->getErrorOutput())->toContain('composer.lock');

    expect($tester->execute([
        'path' => outdatedProject(),
        '--only' => 'not-a-check',
        '--no-banner' => true,
    ]))->toBe(2);

    expect($tester->execute([
        'path' => outdatedProject(),
        '--format' => 'xml',
        '--no-banner' => true,
        '--only' => 'php-eol',
        '--no-cache' => true,
    ]))->toBe(2);
});

it('skips when offline and clears the cache directory from config', function () {
    $project = sys_get_temp_dir().'/excubia-project-'.bin2hex(random_bytes(4));
    mkdir($project);
    $cache = $project.'/cache';
    mkdir($cache);
    file_put_contents($cache.'/'.hash('sha256', 'https://endoflife.date/api/php.json').'.json', '{}');
    copy(outdatedProject().'/composer.json', $project.'/composer.json');
    copy(outdatedProject().'/composer.lock', $project.'/composer.lock');
    file_put_contents($project.'/excubia.json', json_encode(['cache' => ['directory' => 'cache']], JSON_THROW_ON_ERROR));

    $check = cliCheck(new FakeHttpClient([]));

    expect($check->execute([
        'path' => $project,
        '--only' => 'php-eol',
        '--offline' => true,
        '--format' => 'json',
        '--no-banner' => true,
    ]))->toBe(0)
        ->and($check->getDisplay())->toContain('skipped');

    $clear = new CommandTester(new ClearCacheCommand);
    expect($clear->execute(['path' => $project]))->toBe(0)
        ->and($clear->getDisplay())->toBe("Cache cleared.\n")
        ->and(glob($cache.'/*.json'))->toBe([]);
});

it('clears the cache selected by an explicit config in the working project', function (?string $argument) {
    $cacheFile = str_repeat('b', 64).'.json';
    $project = temporaryProject([
        'excubia.json' => '{"cache":{"directory":"default-cache"}}',
        'alternate.json' => '{"cache":{"directory":"alternate-cache"}}',
        'default-cache/'.$cacheFile => '{}',
        'alternate-cache/'.$cacheFile => '{}',
    ]);
    $originalDirectory = getcwd();
    $pathArguments = $argument === null ? [] : ['path' => $argument];

    try {
        chdir($project);
        $tester = new CommandTester(new ClearCacheCommand);

        expect($tester->execute($pathArguments + ['--config' => $project.'/alternate.json']))->toBe(0)
            ->and($tester->getDisplay())->toBe("Cache cleared.\n")
            ->and(is_file($project.'/alternate-cache/'.$cacheFile))->toBeFalse()
            ->and(is_file($project.'/default-cache/'.$cacheFile))->toBeTrue();
    } finally {
        chdir($originalDirectory);
    }
})->with(['omitted path' => [null], 'empty path' => ['']]);

it('reports when cache clear cannot resolve the working directory', function (?string $argument) {
    $project = temporaryProject([]);
    $originalDirectory = getcwd();
    $tester = new CommandTester(new ClearCacheCommand);

    try {
        chdir($project);
        rmdir($project);

        expect($tester->execute($argument === null ? [] : ['path' => $argument], ['capture_stderr_separately' => true]))->toBe(2)
            ->and($tester->getErrorOutput())->toBe("The working directory could not be read.\n");
    } finally {
        chdir($originalDirectory);
    }
})->with(['omitted path' => [null], 'empty path' => ['']]);

it('reports an invalid cache-clear config on the available output stream', function (bool $hasSeparateOutput) {
    $project = temporaryProject([
        'broken.json' => '{"cache":{"ttlHours":-1}}',
    ]);
    $tester = new CommandTester(new ClearCacheCommand);
    $exitCode = $tester->execute(
        ['path' => $project, '--config' => $project.'/broken.json'],
        ['capture_stderr_separately' => $hasSeparateOutput],
    );

    expect($exitCode)->toBe(2);

    if ($hasSeparateOutput) {
        expect($tester->getDisplay())->toBe('')
            ->and($tester->getErrorOutput())->toBe("cache ttlHours must be zero or greater.\n");
    } else {
        expect($tester->getDisplay())->toBe("cache ttlHours must be zero or greater.\n");
    }
})->with(['separate stderr' => true, 'single stream' => false]);

it('writes config text in error messages as plain text', function (bool $isDecorated) {
    $project = temporaryProject([
        'excubia.json' => json_encode(['<bg=red>tag</> '."\u{1b}[31mred\u{1b}]8;;https://example.test\u{7}link" => true]),
    ]);
    $tester = new CommandTester(new ClearCacheCommand);
    $exitCode = $tester->execute(['path' => $project], ['decorated' => $isDecorated, 'capture_stderr_separately' => true]);

    expect($exitCode)->toBe(2)
        ->and($tester->getErrorOutput())->toContain('<bg=red>tag</>')
        ->and($tester->getErrorOutput())->not->toContain("\u{1b}")
        ->and($tester->getErrorOutput())->not->toContain("\u{7}");
})->with(['decorated' => true, 'plain' => false]);

it('names the artisan alias and prints the banner and version', function () {
    expect((new ExcubiaCheckCommand)->getName())->toBe('excubia:check');

    $tester = cliCheck(new FakeHttpClient([
        'https://endoflife.date/api/php.json' => [
            ['cycle' => '8.4', 'eol' => '2028-12-31', 'support' => '2026-12-31', 'lts' => false],
        ],
    ]));
    $tester->execute([
        'path' => dirname(__DIR__).'/Fixtures/Projects/healthy-laravel-13',
        '--only' => 'php-eol',
        '--no-cache' => true,
        '--fail-on' => 'none',
    ]);

    expect($tester->getDisplay())->toContain('Excubia');

    $binary = dirname(__DIR__, 2).'/bin/excubia';
    exec('php '.escapeshellarg($binary).' --version 2>&1', $output, $exitCode);

    expect($exitCode)->toBe(0)
        ->and(implode("\n", $output))->toContain('Excubia');
});

it('prints only the report on stdout of the standalone binary for every machine-readable format', function (ReportFormatEnum $format) {
    // No locked packages and no PHP constraint, so the offline scan makes no request.
    $project = temporaryProject([
        'composer.json' => '{}',
        'composer.lock' => '{"packages": [], "packages-dev": []}',
        'excubia.json' => json_encode(['cache' => ['directory' => 'cache']], JSON_THROW_ON_ERROR),
    ]);
    $binary = dirname(__DIR__, 2).'/bin/excubia';
    exec('php '.escapeshellarg($binary).' check '.escapeshellarg($project).' --offline --fail-on=none --format='.$format->value.' 2>/dev/null', $output, $exitCode);
    $stdout = implode("\n", $output);

    expect($exitCode)->toBe(0)
        ->and($stdout)->not->toContain('Health checks for Laravel apps.')
        ->and(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR))->toBeArray();
})->with(fn (): array => array_values(array_filter(ReportFormatEnum::cases(), static fn (ReportFormatEnum $format): bool => $format->isMachineReadable())));

it('treats json and sarif as the machine-readable formats', function () {
    $machineReadable = [];

    foreach (ReportFormatEnum::cases() as $format) {
        $machineReadable[$format->value] = $format->isMachineReadable();
    }

    expect($machineReadable)->toBe(['table' => false, 'json' => true, 'markdown' => false, 'sarif' => true]);
});

it('registers check, push, and cache:clear in the standalone binary', function () {
    $binary = dirname(__DIR__, 2).'/bin/excubia';
    exec('php '.escapeshellarg($binary).' list --raw 2>&1', $output, $exitCode);

    $commandNames = array_map(static fn (string $line): string => explode(' ', $line)[0], $output);

    expect($exitCode)->toBe(0)
        ->and($commandNames)->toContain('check', 'push', 'cache:clear');
});

it('uses an alternate configuration and reports expired ignore rules on stderr', function () {
    $project = temporaryProject([
        'composer.json' => file_get_contents(outdatedProject().'/composer.json'),
        'composer.lock' => file_get_contents(outdatedProject().'/composer.lock'),
        'excubia.json' => '{"failOn":"none"}',
        'alternate.json' => json_encode([
            'failOn' => 'high',
            'ignore' => [[
                'checkId' => 'php-eol',
                'subject' => 'php',
                'reason' => 'Upgrade planned',
                'until' => '2026-10-30',
            ]],
        ], JSON_THROW_ON_ERROR),
    ]);
    $tester = cliCheck(new FakeHttpClient([
        'https://endoflife.date/api/php.json' => [
            ['cycle' => '8.1', 'eol' => '2025-12-31'],
            ['cycle' => '8.4', 'eol' => '2028-12-31'],
        ],
    ]));
    $exitCode = $tester->execute([
        'path' => $project,
        '--config' => $project.'/alternate.json',
        '--only' => 'php-eol',
        '--format' => 'json',
        '--no-cache' => true,
    ], ['capture_stderr_separately' => true]);

    expect($exitCode)->toBe(1)
        ->and(json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['checks'][0]['status'])->toBe('fail')
        ->and($tester->getErrorOutput())->toBe("Ignore rule for php-eol on php expired on 2026-10-30. The finding is active again. Reason was: Upgrade planned\n");
});
