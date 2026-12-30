<?php

declare(strict_types=1);

use Qiick\Excubia\Contracts\HttpClientContract;
use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Services\NotifyingHttpClientService;
use Qiick\Excubia\Services\ReportPushService;
use Qiick\Excubia\Services\SymfonyHttpClientService;
use Qiick\Excubia\Tests\Support\FakeHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;

const PUSH_SERVICE_APP_URL = 'https://excubia.example.test/';

function pushRuntimeBatch(HttpClientContract $client): void
{
    (new ReportPushService($client))->pushRuntime([], 'batch-id', PUSH_SERVICE_APP_URL, 'project-token', new DateTimeImmutable('2026-12-27 08:00:00'));
}

function pushServiceNotFound(string $url): DataSourceUnavailableException
{
    return new DataSourceUnavailableException('http', 'HTTP 404 from '.$url, null, 404);
}

it('sends every batch to the /api/v1 paths', function (): void {
    $client = new FakeHttpClient([
        'https://excubia.example.test/api/v1/runtime' => ['stored' => true],
        'https://excubia.example.test/api/v1/exceptions' => ['stored' => true],
    ]);
    $service = new ReportPushService($client);

    $service->pushRuntime([], 'batch-runtime', PUSH_SERVICE_APP_URL, 'project-token', new DateTimeImmutable);
    $service->pushExceptions([], 'batch-exceptions', PUSH_SERVICE_APP_URL, 'project-token', new DateTimeImmutable);

    expect($client->calls)->toBe(2)
        ->and($client->requests[0])->toStartWith('POST https://excubia.example.test/api/v1/runtime ')
        ->and($client->requests[1])->toStartWith('POST https://excubia.example.test/api/v1/exceptions ');
});

it('falls back once to the path without /v1 when an older excubia-app answers 404', function (): void {
    $client = new FakeHttpClient(
        ['https://excubia.example.test/api/runtime' => ['stored' => true]],
        ['https://excubia.example.test/api/v1/runtime' => pushServiceNotFound('https://excubia.example.test/api/v1/runtime')],
    );

    pushRuntimeBatch($client);

    expect($client->calls)->toBe(2)
        ->and($client->lastPostUrl)->toBe('https://excubia.example.test/api/runtime')
        ->and($client->postedPayloads[1])->toBe($client->postedPayloads[0])
        ->and($client->lastHeaders)->toBe(['Authorization' => 'Bearer project-token']);
});

it('reports the status of the old path when the fallback fails too', function (): void {
    $client = new FakeHttpClient([], [
        'https://excubia.example.test/api/v1/runtime' => pushServiceNotFound('https://excubia.example.test/api/v1/runtime'),
        'https://excubia.example.test/api/runtime' => new DataSourceUnavailableException('http', 'HTTP 401', null, 401),
    ]);

    expect(fn () => pushRuntimeBatch($client))
        ->toThrow(DataSourceUnavailableException::class, 'excubia-app rejected the project token (HTTP 401).');
    expect($client->calls)->toBe(2);
});

it('does not fall back on an error other than 404', function (): void {
    $client = new FakeHttpClient([
        'https://excubia.example.test/api/runtime' => ['stored' => true],
    ], [
        'https://excubia.example.test/api/v1/runtime' => new DataSourceUnavailableException('http', 'HTTP 413', null, 413),
    ]);

    expect(fn () => pushRuntimeBatch($client))
        ->toThrow(DataSourceUnavailableException::class, 'excubia-app did not accept the runtime batch (HTTP 413).');
    expect($client->calls)->toBe(1);
});

it('sends the fallback to the old path once, without the HTTP retries of the first request', function (bool $isVerbose): void {
    $requestedUrls = [];
    $answers = [
        new MockResponse('{}', ['http_code' => 404]),
        new MockResponse('{}', ['http_code' => 503]),
        new MockResponse('{"stored":true}', ['http_code' => 200]),
    ];
    $mock = new MockHttpClient(function (string $method, string $url) use (&$requestedUrls, &$answers): MockResponse {
        $requestedUrls[] = $method.' '.$url;

        return array_shift($answers);
    });
    $client = new SymfonyHttpClientService(new RetryableHttpClient($mock, SymfonyHttpClientService::retryStrategy(), 2));

    if ($isVerbose) {
        $client = new NotifyingHttpClientService($client, static function (string $notice): void {});
    }

    expect(fn () => pushRuntimeBatch($client))
        ->toThrow(DataSourceUnavailableException::class, 'excubia-app did not accept the runtime batch (HTTP 503).');
    expect($requestedUrls)->toBe([
        'POST https://excubia.example.test/api/v1/runtime',
        'POST https://excubia.example.test/api/runtime',
    ]);
})->with(['transport' => [false], 'verbose decorator' => [true]]);

it('keeps stable version 4 identifiers for both halves of a report batch', function () {
    expect(ReportPushService::derivedBatchId('test-parent', 1))->toBe('f462cc4d-5dd7-4a14-8e82-c0e1995df9f2')
        ->and(ReportPushService::derivedBatchId('test-parent', 2))->toBe('00b731be-f2e3-44fb-af21-8885ac4f3992');
});
