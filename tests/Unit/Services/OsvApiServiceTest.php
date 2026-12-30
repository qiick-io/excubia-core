<?php

declare(strict_types=1);

use Qiick\Excubia\Data\OsvVulnerabilityData;
use Qiick\Excubia\Services\OsvApiService;
use Qiick\Excubia\Services\ResponseCacheService;
use Qiick\Excubia\Tests\Support\FakeHttpClient;

const OSV_QUERY_BATCH_URL = 'https://api.osv.dev/v1/querybatch';

/**
 * Queries OSV.dev through a fake client and fails on any PHP warning, so a
 * malformed answer must be skipped on purpose rather than by accident.
 *
 * @param  list<array{name: string, version: string}>  $packages
 * @return list<OsvVulnerabilityData>
 */
function osvVulnerabilities(array $packages, array $document, ?FakeHttpClient &$client = null): array
{
    $client = new FakeHttpClient([OSV_QUERY_BATCH_URL => $document]);
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });

    try {
        return (new OsvApiService($client, new ResponseCacheService(null, 24, false, true)))->vulnerabilities($packages);
    } finally {
        restore_error_handler();
    }
}

/**
 * @return array{package: array{name: string, ecosystem: string}, version: string}
 */
function osvQuery(string $name, string $version): array
{
    return ['package' => ['name' => $name, 'ecosystem' => 'npm'], 'version' => $version];
}

it('queries only npm names and versions that are safe to send', function () {
    $client = null;

    osvVulnerabilities([
        ['name' => 'bad name', 'version' => '1.0.0'],
        ['name' => 'lodash', 'version' => '4.17.20'],
        ['name' => 'a..b', 'version' => '1.0.0'],
        ['name' => 'empty-version', 'version' => ''],
        ['name' => 'left-pad', 'version' => '1.3.0'],
        ['name' => 'line-break', 'version' => "1.0.0\nx"],
        ['name' => '@scope/pkg', 'version' => '2.0.0'],
    ], ['results' => []], $client);

    expect($client->postedPayloads)->toBe([['queries' => [
        osvQuery('lodash', '4.17.20'),
        osvQuery('left-pad', '1.3.0'),
        osvQuery('@scope/pkg', '2.0.0'),
    ]]]);
});

it('sends nothing when no package is safe to query', function () {
    $client = null;

    expect(osvVulnerabilities([['name' => 'bad name', 'version' => '1.0.0']], ['results' => []], $client))->toBe([])
        ->and($client->calls)->toBe(0);
});

it('skips malformed results and vulnerabilities and keeps the valid ones', function () {
    $vulnerabilities = osvVulnerabilities([
        ['name' => 'first', 'version' => '1.0.0'],
        ['name' => 'second', 'version' => '2.0.0'],
        ['name' => 'third', 'version' => '3.0.0'],
    ], ['results' => [
        ['next_page_token' => 'no vulns key'],
        ['vulns' => [['summary' => 'no id'], 'not an object', ['id' => 'GHSA-second']]],
        'not an object',
        ['vulns' => [['id' => 'GHSA-beyond-the-queries']]],
    ]]);

    expect($vulnerabilities)->toEqual([new OsvVulnerabilityData('second', '2.0.0', 'GHSA-second', null)]);
});

it('treats results that are not a list as no vulnerabilities', function () {
    expect(osvVulnerabilities([['name' => 'lodash', 'version' => '4.17.20']], ['results' => 'unexpected']))->toBe([]);
});

it('reuses a cached batch offline only for the same queries', function () {
    $directory = sys_get_temp_dir().'/excubia-osv-'.bin2hex(random_bytes(4));
    $online = new OsvApiService(
        new FakeHttpClient([OSV_QUERY_BATCH_URL => ['results' => [['vulns' => [['id' => 'GHSA-cached']]]]]]),
        new ResponseCacheService($directory, 24, false, false),
    );
    $offline = new OsvApiService(new FakeHttpClient([]), new ResponseCacheService($directory, 24, true, false));
    $lodash = [['name' => 'lodash', 'version' => '4.17.20']];
    $expected = [new OsvVulnerabilityData('lodash', '4.17.20', 'GHSA-cached', null)];

    expect($online->vulnerabilities($lodash))->toEqual($expected)
        ->and($offline->vulnerabilities($lodash))->toEqual($expected)
        ->and($offline->vulnerabilitiesIfAvailable([['name' => 'lodash', 'version' => '4.17.21']]))->toBeNull()
        ->and($offline->vulnerabilitiesIfAvailable([['name' => 'left-pad', 'version' => '1.3.0']]))->toBeNull();
});
