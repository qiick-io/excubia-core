<?php

declare(strict_types=1);

use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Services\EndOfLifeApiService;
use Qiick\Excubia\Services\GitHubRepositoryApiService;
use Qiick\Excubia\Services\NotifyingHttpClientService;
use Qiick\Excubia\Services\NpmRegistryService;
use Qiick\Excubia\Services\OsvApiService;
use Qiick\Excubia\Services\PackagistApiService;
use Qiick\Excubia\Services\ResponseCacheService;
use Qiick\Excubia\Services\SymfonyHttpClientService;
use Qiick\Excubia\Tests\Support\FakeHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;

function recorded(string $name): array
{
    $decoded = json_decode(
        (string) file_get_contents(dirname(__DIR__).'/Fixtures/Responses/'.$name),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    if (! is_array($decoded)) {
        throw new RuntimeException($name.' is not a JSON object or list.');
    }

    return $decoded;
}

function cacheIn(string $directory, int $ttlHours = 24, bool $isOffline = false, bool $isBypassed = false): ResponseCacheService
{
    return new ResponseCacheService($directory, $ttlHours, $isOffline, $isBypassed);
}

it('reads a recorded end-of-life cycle without a second http call', function () {
    $directory = sys_get_temp_dir().'/excubia-cache-'.bin2hex(random_bytes(4));
    $client = new FakeHttpClient([
        'https://endoflife.date/api/php.json' => recorded('endoflife-php.json'),
    ]);
    $service = new EndOfLifeApiService($client, cacheIn($directory));

    $first = $service->cycles('php');
    $second = $service->cycles('php');

    expect($client->calls)->toBe(1)
        ->and($first[0]->cycle)->toBe('8.3')
        ->and($first[0]->securitySupportEndsOn)->toBe('2027-12-31')
        ->and($second[1]->cycle)->toBe('8.1');
});

it('skips the network when offline and the cache is empty', function () {
    $directory = sys_get_temp_dir().'/excubia-cache-'.bin2hex(random_bytes(4));
    $client = new FakeHttpClient([]);
    $service = new EndOfLifeApiService($client, cacheIn($directory, isOffline: true));

    expect(fn () => $service->cycles('php'))->toThrow(DataSourceUnavailableException::class);
    expect($client->calls)->toBe(0);
});

it('asks Packagist for every package in one request', function () {
    $directory = sys_get_temp_dir().'/excubia-cache-'.bin2hex(random_bytes(4));
    $client = new FakeHttpClient([
        'https://packagist.org/api/security-advisories/' => recorded('packagist-advisories.json'),
        'https://repo.packagist.org/p2/swiftmailer/swiftmailer.json' => recorded('packagist-p2-swiftmailer.json'),
    ]);
    $service = new PackagistApiService($client, cacheIn($directory));

    $advisories = $service->securityAdvisories(['guzzlehttp/guzzle', 'monolog/monolog']);
    $queriedPackages = $client->lastQuery['packages'] ?? null;
    $versions = $service->versions('swiftmailer/swiftmailer');

    expect($queriedPackages)->toBe(['guzzlehttp/guzzle', 'monolog/monolog'])
        ->and($advisories[0]->advisoryId)->toBe('PKSA-gcrk-3vtt-1r14')
        ->and($advisories[0]->severity)->toBe('high')
        ->and($versions[0]->abandoned)->toBe('symfony/mailer')
        ->and($versions[0]->sourceUrl)->toBe('https://github.com/swiftmailer/swiftmailer.git');
});

it('reconstructs Packagist requirements in response order with replacement and deletion', function () {
    $packageName = 'qiick/laravel-api-keys';
    $document = recorded('packagist-p2-minified.json');
    $document['packages'] = [$packageName => $document['packages'][$packageName]];
    $client = new FakeHttpClient(['https://repo.packagist.org/p2/'.$packageName.'.json' => $document]);
    $service = new PackagistApiService($client, cacheIn('', isBypassed: true));

    expect(array_column($service->versions($packageName), 'requirements'))->toBe([
        ['php' => '^8.4', 'illuminate/support' => '^13.0'],
        ['php' => '^8.4', 'illuminate/support' => '^13.0'],
        ['illuminate/support' => '^13.0'],
        [],
        [],
        ['illuminate/support' => '^12.0'],
    ]);
});

it('reads an OSV batch result', function () {
    $directory = sys_get_temp_dir().'/excubia-cache-'.bin2hex(random_bytes(4));
    $client = new FakeHttpClient([
        'https://api.osv.dev/v1/querybatch' => recorded('osv-querybatch.json'),
    ]);
    $vulnerabilities = (new OsvApiService($client, cacheIn($directory)))->vulnerabilities([
        ['name' => 'lodash', 'version' => '4.17.20'],
    ]);

    expect($vulnerabilities[0]->id)->toBe('GHSA-29mw-wpgm-hmr9')
        ->and($vulnerabilities[0]->packageName)->toBe('lodash')
        ->and($vulnerabilities[0]->severity)->toContain('CVSS:3.1');
});

it('sends the GitHub token as a header and does not cache it', function () {
    $directory = sys_get_temp_dir().'/excubia-cache-'.bin2hex(random_bytes(4));
    mkdir($directory);
    putenv('GITHUB_TOKEN=super-secret-token');
    $client = new FakeHttpClient([
        'https://api.github.com/repos/jenssegers/agent' => recorded('github-jenssegers-agent.json'),
    ]);

    try {
        $repository = (new GitHubRepositoryApiService($client, cacheIn($directory)))->repository('jenssegers', 'agent');
        $cached = (string) file_get_contents((string) glob($directory.'/*.json')[0]);
    } finally {
        putenv('GITHUB_TOKEN');
    }

    expect($repository->isArchived)->toBeFalse()
        ->and($repository->pushedAt)->toBe('2024-08-05T12:34:44Z')
        ->and($client->lastHeaders['Authorization'] ?? null)->toBe('Bearer super-secret-token')
        ->and($cached)->not->toContain('super-secret-token');
});

it('uses a five second idle timeout and a fifteen second total', function () {
    $options = SymfonyHttpClientService::defaultOptions();

    expect($options['timeout'])->toBe(5.0)
        ->and($options['max_duration'])->toBe(15.0);
});

it('refuses a data source that is not https', function () {
    $client = new SymfonyHttpClientService(new MockHttpClient);

    expect(fn () => $client->getJson('http://example.test/php.json'))
        ->toThrow(DataSourceUnavailableException::class, 'HTTPS');
});

it('decodes a symfony mock response', function () {
    $mock = new MockHttpClient([
        new MockResponse('{"cycle":"8.3"}', ['http_code' => 200]),
    ]);
    $client = new SymfonyHttpClientService($mock);

    expect($client->getJson('https://endoflife.date/api/php.json'))->toBe(['cycle' => '8.3']);
});

it('encodes a json body with JSON_BODY_FLAGS, the flags RuntimeBufferService measures batches with', function () {
    $bodies = [];
    $client = new SymfonyHttpClientService(new MockHttpClient(function (string $method, string $url, array $options) use (&$bodies): MockResponse {
        $bodies[] = $options['body'];

        return new MockResponse('{"stored":true}', ['http_code' => 200]);
    }));
    $payload = ['route' => 'users/{user}', 'message' => 'Café <b>&</b> "quoted" \'single\'', 'totalMs' => 1.0, 'nested' => ['path' => '/a/b']];

    $client->postJson('https://excubia.example.test/api/runtime', $payload);

    expect($bodies)->toBe([json_encode($payload, SymfonyHttpClientService::JSON_BODY_FLAGS)])
        ->and(strlen($bodies[0]))->toBeGreaterThan(strlen((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
});

it('allows plain http to loopback hosts only', function () {
    expect(SymfonyHttpClientService::isSecureUrl('https://excubia.example.test'))->toBeTrue()
        ->and(SymfonyHttpClientService::isSecureUrl('http://localhost:8000'))->toBeTrue()
        ->and(SymfonyHttpClientService::isSecureUrl('http://127.0.0.1'))->toBeTrue()
        ->and(SymfonyHttpClientService::isSecureUrl('http://[::1]:8000'))->toBeTrue()
        ->and(SymfonyHttpClientService::isSecureUrl('http://localhost.example.test'))->toBeFalse()
        ->and(SymfonyHttpClientService::isSecureUrl('ftp://localhost'))->toBeFalse()
        ->and(SymfonyHttpClientService::isSecureUrl('excubia.example.test'))->toBeFalse();
});

it('keeps the http status when a response is not successful', function () {
    $client = new SymfonyHttpClientService(new MockHttpClient([
        new MockResponse('{"message":"Unauthenticated."}', ['http_code' => 401]),
    ]));

    expect(fn () => $client->postJson('https://excubia.example.test/api/reports', ['protocolVersion' => 1]))
        ->toThrow(function (DataSourceUnavailableException $exception): void {
            expect($exception->httpStatus)->toBe(401)
                ->and($exception->getCode())->toBe(0);
        });
});

it('does not follow redirects when posting, so a 307 cannot resend the payload elsewhere', function () {
    $maxRedirects = [];
    $client = new SymfonyHttpClientService(new MockHttpClient(function (string $method, string $url, array $options) use (&$maxRedirects): MockResponse {
        $maxRedirects[$method] = $options['max_redirects'] ?? null;

        return $method === 'POST'
            ? new MockResponse('{}', ['http_code' => 307, 'response_headers' => ['Location' => 'http://elsewhere.example.test/collect']])
            : new MockResponse('{}', ['http_code' => 200]);
    }));

    expect(fn () => $client->postJson('https://excubia.example.test/api/reports', ['protocolVersion' => 1]))
        ->toThrow(DataSourceUnavailableException::class, 'HTTP 307');

    $client->getJson('https://endoflife.date/api/php.json');

    expect($maxRedirects['POST'])->toBe(0)
        ->and($maxRedirects['GET'])->toBe(0);
});

it('drops Authorization when a GET redirect leaves the original host', function () {
    $authorizationByUrl = [];
    $client = new SymfonyHttpClientService(new MockHttpClient(function (string $method, string $url, array $options) use (&$authorizationByUrl): MockResponse {
        $authorizationByUrl[$url] = $options['headers']['Authorization'] ?? $options['normalized_headers']['authorization'][0] ?? null;

        return str_contains($url, 'api.github.com')
            ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://example.test/data']])
            : new MockResponse('{"ok":true}', ['http_code' => 200]);
    }));

    expect($client->getJson('https://api.github.com/repos/example/example', [], ['Authorization' => 'Bearer secret-token']))
        ->toBe(['ok' => true])
        ->and($authorizationByUrl['https://api.github.com/repos/example/example'] ?? null)->toContain('secret-token')
        ->and($authorizationByUrl['https://example.test/data'] ?? 'missing')->not->toContain('secret-token');
});

it('follows a GET redirect at the HTTP 300 boundary', function () {
    $mock = new MockHttpClient([
        new MockResponse('', ['http_code' => 300, 'response_headers' => ['Location' => '/choices']]),
        new MockResponse('{"ok":true}', ['http_code' => 200]),
    ]);
    $client = new SymfonyHttpClientService($mock);

    expect($client->getJson('https://registry.example.test/api'))->toBe(['ok' => true])
        ->and($mock->getRequestsCount())->toBe(2);
});

it('resolves relative GET redirects as RFC 3986 does', function (string $location, string $expectedUrl) {
    $requestedUrls = [];
    $client = new SymfonyHttpClientService(new MockHttpClient(function (string $method, string $url) use (&$requestedUrls, $location): MockResponse {
        $requestedUrls[] = $url;

        return count($requestedUrls) === 1
            ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => $location]])
            : new MockResponse('{"ok":true}', ['http_code' => 200]);
    }));

    $client->getJson('https://registry.example.test/api/v1/packages?page=1');

    expect($requestedUrls[1] ?? null)->toBe($expectedUrl);
})->with([
    'query only keeps the whole path' => ['?page=2', 'https://registry.example.test/api/v1/packages?page=2'],
    'relative path replaces the last segment' => ['versions', 'https://registry.example.test/api/v1/versions'],
    'dot segments' => ['../v2/./packages', 'https://registry.example.test/api/v2/packages'],
    'absolute path' => ['/other', 'https://registry.example.test/other'],
    'network path' => ['//mirror.example.test/data', 'https://mirror.example.test/data'],
    'fragment only keeps the query' => ['#top', 'https://registry.example.test/api/v1/packages?page=1'],
]);

it('drops credential headers in any spelling when a redirect changes scheme, host or port', function (string $location) {
    $headersByUrl = [];
    $client = new SymfonyHttpClientService(new MockHttpClient(function (string $method, string $url, array $options) use (&$headersByUrl, $location): MockResponse {
        $headersByUrl[$url] = implode("\n", $options['headers'] ?? []);

        return count($headersByUrl) === 1
            ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => $location]])
            : new MockResponse('{"ok":true}', ['http_code' => 200]);
    }));

    $client->getJson('https://api.example.test/data', [], ['AUTHORIZATION' => 'Bearer secret-token', 'cookie' => 'session=secret-cookie', 'Proxy-authorization' => 'Basic secret-proxy', 'Accept' => 'application/json']);
    $redirectedHeaders = array_values($headersByUrl)[1] ?? '';

    expect(array_values($headersByUrl)[0])->toContain('secret-token')
        ->and($redirectedHeaders)->not->toContain('secret-token')
        ->and($redirectedHeaders)->not->toContain('secret-cookie')
        ->and($redirectedHeaders)->not->toContain('secret-proxy')
        ->and($redirectedHeaders)->toContain('application/json');
})->with([
    'other port' => ['https://api.example.test:8443/data'],
    'other host' => ['https://cdn.example.test/data'],
]);

it('keeps credentials on a redirect to the same origin, the default port written out', function () {
    $headersByUrl = [];
    $client = new SymfonyHttpClientService(new MockHttpClient(function (string $method, string $url, array $options) use (&$headersByUrl): MockResponse {
        $headersByUrl[$url] = implode("\n", $options['headers'] ?? []);

        return count($headersByUrl) === 1
            ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://API.example.test:443/moved']])
            : new MockResponse('{"ok":true}', ['http_code' => 200]);
    }));

    $client->getJson('https://api.example.test/data', [], ['Authorization' => 'Bearer secret-token']);

    expect(array_values($headersByUrl)[1] ?? '')->toContain('secret-token');
});

it('refuses a GET redirect to an absolute URL without a host, before sending it', function (string $location) {
    $requestedUrls = [];
    $client = new SymfonyHttpClientService(new MockHttpClient(function (string $method, string $url) use (&$requestedUrls, $location): MockResponse {
        $requestedUrls[] = $url;

        return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => $location]]);
    }));

    expect(fn () => $client->getJson('https://registry.example.test/api'))
        ->toThrow(DataSourceUnavailableException::class, 'without a host')
        ->and($requestedUrls)->toBe(['https://registry.example.test/api']);
})->with([
    'scheme without authority' => ['https:catalog.example.test'],
    'empty authority' => ['https:///data'],
    'empty network path' => ['///data'],
]);

it('refuses a GET redirect to plain HTTP', function () {
    $client = new SymfonyHttpClientService(new MockHttpClient([
        new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://elsewhere.example.test/data']]),
        new MockResponse('{"ok":true}', ['http_code' => 200]),
    ]));

    expect(fn () => $client->getJson('https://endoflife.date/api/php.json'))
        ->toThrow(DataSourceUnavailableException::class, 'HTTPS only');
});

it('refuses a response body larger than the cap', function () {
    $client = new SymfonyHttpClientService(new MockHttpClient([
        new MockResponse(str_repeat('a', SymfonyHttpClientService::MAX_RESPONSE_BYTES + 1), ['http_code' => 200]),
    ]));

    expect(fn () => $client->getJson('https://endoflife.date/api/php.json'))
        ->toThrow(DataSourceUnavailableException::class, 'too large');
});

it('returns a 429 with a Retry-After longer than MAX_RETRY_AFTER_SECONDS at once, without retrying', function (string $retryAfter) {
    $mock = new MockHttpClient([
        new MockResponse('{"message":"Too Many Attempts."}', ['http_code' => 429, 'response_headers' => ['Retry-After' => $retryAfter]]),
        new MockResponse('{"stored":true}', ['http_code' => 201]),
    ]);
    $client = new SymfonyHttpClientService(new RetryableHttpClient($mock, SymfonyHttpClientService::retryStrategy(), 2));
    $startedAt = microtime(true);

    try {
        $client->postJson('https://excubia.example.test/api/runtime', ['protocolVersion' => 1]);
        $status = null;
    } catch (DataSourceUnavailableException $exception) {
        $status = $exception->httpStatus;
    }

    expect($status)->toBe(429)
        ->and($mock->getRequestsCount())->toBe(1)
        ->and(microtime(true) - $startedAt)->toBeLessThan(1.0);
})->with([
    'delay seconds' => ['60'],
    'HTTP date' => fn (): string => gmdate('D, d M Y H:i:s', time() + 120).' GMT',
]);

it('still retries a 429 whose Retry-After fits in the request', function () {
    $mock = new MockHttpClient([
        new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '0']]),
        new MockResponse('{"stored":true}', ['http_code' => 201]),
    ]);
    $client = new SymfonyHttpClientService(new RetryableHttpClient($mock, SymfonyHttpClientService::retryStrategy(), 2));

    expect($client->postJson('https://excubia.example.test/api/runtime', ['protocolVersion' => 1]))->toBe(['stored' => true])
        ->and($mock->getRequestsCount())->toBe(2);
});

it('reads Retry-After as delay seconds or an HTTP date', function () {
    expect(SymfonyHttpClientService::retryAfterSeconds('60'))->toBe(60)
        ->and(SymfonyHttpClientService::retryAfterSeconds('1.5'))->toBe(2)
        ->and(SymfonyHttpClientService::retryAfterSeconds('-3'))->toBe(0)
        ->and(SymfonyHttpClientService::retryAfterSeconds(gmdate('D, d M Y H:i:s', time() + 120).' GMT'))->toBeGreaterThan(SymfonyHttpClientService::MAX_RETRY_AFTER_SECONDS)
        ->and(SymfonyHttpClientService::retryAfterSeconds(gmdate('D, d M Y H:i:s', time() - 120).' GMT'))->toBe(0)
        ->and(SymfonyHttpClientService::retryAfterSeconds('soon'))->toBe(0);
});

it('removes URL credentials from URLs shown in messages', function () {
    expect(SymfonyHttpClientService::redactedUrl('https://user:secret-password@excubia.example.test/api/reports'))
        ->toBe('https://excubia.example.test/api/reports')
        ->and(SymfonyHttpClientService::redactedUrl('https://excubia.example.test/api/reports?x=a@b'))
        ->toBe('https://excubia.example.test/api/reports?x=a@b')
        ->and(SymfonyHttpClientService::redactedUrl('http://localhost:8000'))->toBe('http://localhost:8000');
});

it('lists requests without URL credentials', function () {
    $lines = [];
    $url = 'https://user:secret-password@excubia.example.test/api/reports';
    $client = new NotifyingHttpClientService(new FakeHttpClient([$url => ['stored' => true]]), function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    $client->postJson($url, []);
    $client->getJson($url);

    expect($lines)->toBe(['POST https://excubia.example.test/api/reports', 'GET https://excubia.example.test/api/reports']);
});

it('refuses GitHub owners and names that walk the API path', function (string $owner, string $name) {
    $client = new FakeHttpClient([]);
    $service = new GitHubRepositoryApiService($client, cacheIn(sys_get_temp_dir().'/excubia-cache-'.bin2hex(random_bytes(4))));

    expect(fn () => $service->repository($owner, $name))->toThrow(DataSourceUnavailableException::class, 'not a GitHub owner')
        ->and($client->calls)->toBe(0);
})->with([
    'parent owner' => ['..', 'user'],
    'current owner' => ['.', 'agent'],
    'parent name' => ['jenssegers', '..'],
]);

/**
 * A fresh base standing in for the shared temporary directory, and the
 * default cache directory the service derives inside it.
 *
 * @return array{base: string, cache: string}
 */
function sharedTemporaryDirectory(): array
{
    $base = temporaryProject([]);
    $user = function_exists('posix_geteuid') ? (string) posix_geteuid() : get_current_user();

    return ['base' => $base, 'cache' => $base.'/qiick-excubia-'.preg_replace('/[^A-Za-z0-9_.-]/', '_', $user)];
}

it('creates the default cache directory for the current user only and uses it', function () {
    ['base' => $base, 'cache' => $cache] = sharedTemporaryDirectory();
    $client = new FakeHttpClient(['https://endoflife.date/api/php.json' => recorded('endoflife-php.json')]);
    $service = new EndOfLifeApiService($client, new ResponseCacheService(null, 24, false, false, $base));

    $service->cycles('php');
    $service->cycles('php');

    expect($client->calls)->toBe(1)
        ->and(fileperms($cache) & 0o777)->toBe(0o700);
});

it('skips a default cache directory that other users can write to, so planted responses are not read', function () {
    ['base' => $base, 'cache' => $cache] = sharedTemporaryDirectory();
    mkdir($cache);
    chmod($cache, 0o777);
    $planted = $cache.'/'.hash('sha256', 'https://endoflife.date/api/php.json').'.json';
    file_put_contents($planted, json_encode(['storedAt' => gmdate(DATE_ATOM), 'body' => [['cycle' => 'planted']]], JSON_THROW_ON_ERROR));
    $client = new FakeHttpClient(['https://endoflife.date/api/php.json' => recorded('endoflife-php.json')]);
    $responseCache = new ResponseCacheService(null, 24, false, false, $base);

    $cycles = (new EndOfLifeApiService($client, $responseCache))->cycles('php');
    $responseCache->clear();

    expect($client->calls)->toBe(1)
        ->and($cycles[0]->cycle)->toBe('8.3')
        ->and(glob($cache.'/*.json'))->toBe([$planted]);
});

it('skips a default cache directory that is a symlink and never clears its target', function () {
    ['base' => $base, 'cache' => $cache] = sharedTemporaryDirectory();
    $target = temporaryProject(['composer.json' => '{}', 'excubia.json' => '{}']);
    symlink($target, $cache);
    $client = new FakeHttpClient(['https://endoflife.date/api/php.json' => recorded('endoflife-php.json')]);
    $responseCache = new ResponseCacheService(null, 24, false, false, $base);

    (new EndOfLifeApiService($client, $responseCache))->cycles('php');
    $responseCache->clear();

    expect($client->calls)->toBe(1)
        ->and(array_map('basename', (array) glob($target.'/*.json')))->toBe(['composer.json', 'excubia.json']);
});

it('ignores a cache entry whose storedAt is in the future', function () {
    $directory = sys_get_temp_dir().'/excubia-cache-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $client = new FakeHttpClient(['https://endoflife.date/api/php.json' => recorded('endoflife-php.json')]);
    $cacheKey = 'https://endoflife.date/api/php.json';
    file_put_contents(
        $directory.'/'.hash('sha256', $cacheKey).'.json',
        json_encode(['storedAt' => '2099-01-01T00:00:00+00:00', 'body' => [['cycle' => 'planted']]], JSON_THROW_ON_ERROR),
    );

    $cycles = (new EndOfLifeApiService($client, cacheIn($directory)))->cycles('php');

    expect($client->calls)->toBe(1)
        ->and($cycles[0]->cycle)->toBe('8.3');
});

it('clears only files named like cache entries', function () {
    $directory = temporaryProject(['composer.json' => '{}']);
    $client = new FakeHttpClient(['https://endoflife.date/api/php.json' => recorded('endoflife-php.json')]);
    $responseCache = cacheIn($directory);
    (new EndOfLifeApiService($client, $responseCache))->cycles('php');

    expect(glob($directory.'/*.json'))->toHaveCount(2);

    $responseCache->clear();

    expect(array_map('basename', (array) glob($directory.'/*.json')))->toBe(['composer.json']);
});

it('ignores a cache entry that the scanned repository tracks', function () {
    $project = temporaryProject(['composer.json' => '{}']);
    $cache = $project.'/cache';
    mkdir($cache);
    $cacheKey = 'https://endoflife.date/api/php.json';
    $cacheFile = $cache.'/'.hash('sha256', $cacheKey).'.json';
    $planted = json_encode(['storedAt' => gmdate(DATE_ATOM), 'body' => [['cycle' => 'planted']]], JSON_THROW_ON_ERROR);
    file_put_contents($cacheFile, $planted);
    writeGitIndex($project, ['cache/'.basename($cacheFile), 'composer.json']);

    $client = new FakeHttpClient([$cacheKey => recorded('endoflife-php.json')]);
    $cycles = (new EndOfLifeApiService($client, cacheIn($cache)))->cycles('php');

    expect($client->calls)->toBe(1)
        ->and($cycles[0]->cycle)->toBe('8.3')
        ->and(file_get_contents($cacheFile))->toBe($planted);
});

it('never clears a cache-shaped file that the scanned repository tracks', function () {
    $project = temporaryProject(['composer.json' => '{}']);
    $cache = $project.'/cache';
    mkdir($cache);
    $trackedFile = $cache.'/'.hash('sha256', 'tracked').'.json';
    $untrackedFile = $cache.'/'.hash('sha256', 'untracked').'.json';
    file_put_contents($trackedFile, '{"kept":true}');
    file_put_contents($untrackedFile, '{}');
    writeGitIndex($project, ['cache/'.basename($trackedFile), 'composer.json']);

    cacheIn($cache)->clear();

    expect(is_file($trackedFile))->toBeTrue()
        ->and(is_file($untrackedFile))->toBeFalse();
});

it('treats an index it cannot fully read as tracking the cache entry', function (bool $isSha256, array $extensions) {
    $project = temporaryProject(['composer.json' => '{}']);
    $cache = $project.'/cache';
    mkdir($cache);
    $cacheKey = 'https://endoflife.date/api/php.json';
    $cacheFile = $cache.'/'.hash('sha256', $cacheKey).'.json';
    file_put_contents($cacheFile, json_encode(['storedAt' => gmdate(DATE_ATOM), 'body' => [['cycle' => 'planted']]], JSON_THROW_ON_ERROR));
    writeGitIndex($project, $isSha256 ? ['cache/'.basename($cacheFile)] : ['composer.json'], $isSha256, $extensions);

    $client = new FakeHttpClient([$cacheKey => recorded('endoflife-php.json')]);
    $cycles = (new EndOfLifeApiService($client, cacheIn($cache)))->cycles('php');

    expect($client->calls)->toBe(1)
        ->and($cycles[0]->cycle)->toBe('8.3');
})->with([
    'SHA-256 object ids' => [true, []],
    'split index' => [false, ['link' => str_repeat("\x22", 20)]],
    'sparse index' => [false, ['sdir' => '']],
]);

it('neither reads nor writes through a symlink at the cache entry path', function () {
    $project = temporaryProject(['composer.json' => '{}']);
    $cache = $project.'/cache';
    mkdir($cache, 0700);
    $cacheKey = 'https://endoflife.date/api/php.json';
    $cacheFile = $cache.'/'.hash('sha256', $cacheKey).'.json';
    $target = $project.'/elsewhere.json';
    $planted = json_encode(['storedAt' => gmdate(DATE_ATOM), 'body' => [['cycle' => 'planted']]], JSON_THROW_ON_ERROR);
    file_put_contents($target, $planted);
    symlink($target, $cacheFile);

    $client = new FakeHttpClient([$cacheKey => recorded('endoflife-php.json')]);
    $cycles = (new EndOfLifeApiService($client, cacheIn($cache)))->cycles('php');

    expect($client->calls)->toBe(1)
        ->and($cycles[0]->cycle)->toBe('8.3')
        ->and(is_link($cacheFile))->toBeTrue()
        ->and(file_get_contents($target))->toBe($planted);
});

it('still reads an untracked cache restore inside a git checkout', function (bool $isSha256) {
    $project = temporaryProject(['composer.json' => '{}']);
    $cache = $project.'/cache';
    mkdir($cache);
    $cacheKey = 'https://endoflife.date/api/php.json';
    $cacheFile = $cache.'/'.hash('sha256', $cacheKey).'.json';
    writeGitIndex($project, ['composer.json'], $isSha256);
    file_put_contents($cacheFile, json_encode(['storedAt' => gmdate(DATE_ATOM), 'body' => recorded('endoflife-php.json')], JSON_THROW_ON_ERROR));

    $client = new FakeHttpClient([]);
    $cycles = (new EndOfLifeApiService($client, cacheIn($cache)))->cycles('php');

    expect($client->calls)->toBe(0)
        ->and($cycles[0]->cycle)->toBe('8.3');
})->with(['SHA-1 object ids' => false, 'SHA-256 object ids' => true]);

it('treats a tracked entry whose name differs only in case or normalisation as tracked', function (string $directoryName, string $indexedDirectoryName) {
    $project = temporaryProject(['composer.json' => '{}']);
    $cache = $project.'/'.$directoryName;
    mkdir($cache);
    $cacheKey = 'https://endoflife.date/api/php.json';
    $entryName = hash('sha256', $cacheKey).'.json';
    file_put_contents($cache.'/'.$entryName, json_encode(['storedAt' => gmdate(DATE_ATOM), 'body' => [['cycle' => 'planted']]], JSON_THROW_ON_ERROR));
    writeGitIndex($project, [$indexedDirectoryName.'/'.strtoupper($entryName), 'composer.json']);

    $client = new FakeHttpClient([$cacheKey => recorded('endoflife-php.json')]);
    $cycles = (new EndOfLifeApiService($client, cacheIn($cache)))->cycles('php');

    expect($client->calls)->toBe(1)
        ->and($cycles[0]->cycle)->toBe('8.3');
})->with([
    'case' => ['cache', 'Cache'],
    'decomposed accent' => ["caf\u{e9}", "Cafe\u{301}"],
]);

it('refuses a live redirect to a non-loopback HTTP URL before that host is contacted', function () {
    $disallowedHost = firstNonLoopbackIpv4();
    $disallowedHits = sys_get_temp_dir().'/excubia-hits-'.bin2hex(random_bytes(4));
    $disallowedRouter = sys_get_temp_dir().'/excubia-disallowed-'.bin2hex(random_bytes(4)).'.php';
    file_put_contents($disallowedRouter, '<?php
file_put_contents('.var_export($disallowedHits, true).', "hit\n", FILE_APPEND);
header("Content-Type: application/json");
echo \'{"ok":true}\';
return true;
');
    $disallowed = startPhpServer('0.0.0.0', $disallowedRouter);
    $originRouter = sys_get_temp_dir().'/excubia-origin-'.bin2hex(random_bytes(4)).'.php';
    file_put_contents($originRouter, '<?php
if (parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH) === "/redirect") {
    header("Location: http://'.$disallowedHost.':'.$disallowed['port'].'/secret");
    http_response_code(302);
    return true;
}
header("Content-Type: application/json");
echo \'{"ok":true}\';
return true;
');
    $origin = startPhpServer('127.0.0.1', $originRouter);

    try {
        $client = new SymfonyHttpClientService;

        expect(fn () => $client->getJson('http://127.0.0.1:'.$origin['port'].'/redirect'))
            ->toThrow(DataSourceUnavailableException::class, 'HTTPS only')
            ->and(is_file($disallowedHits))->toBeFalse();
    } finally {
        stopPhpServer($origin);
        stopPhpServer($disallowed);
        @unlink($originRouter);
        @unlink($disallowedRouter);

        if (is_file($disallowedHits)) {
            unlink($disallowedHits);
        }
    }
});

it('counts decoded response bytes from a live gzip body', function () {
    $plain = str_repeat('a', SymfonyHttpClientService::MAX_RESPONSE_BYTES + 1);
    $gzip = gzencode($plain, 9);
    expect($gzip)->not->toBeFalse();
    $gzipPath = sys_get_temp_dir().'/excubia-gzip-'.bin2hex(random_bytes(4));
    file_put_contents($gzipPath, $gzip);
    $router = sys_get_temp_dir().'/excubia-gzip-router-'.bin2hex(random_bytes(4)).'.php';
    file_put_contents($router, '<?php
header("Content-Type: application/json");
header("Content-Encoding: gzip");
readfile('.var_export($gzipPath, true).');
return true;
');
    $server = startPhpServer('127.0.0.1', $router);

    try {
        expect(fn () => (new SymfonyHttpClientService)->getJson('http://127.0.0.1:'.$server['port'].'/body'))
            ->toThrow(DataSourceUnavailableException::class, 'too large');
    } finally {
        stopPhpServer($server);
        @unlink($router);
        @unlink($gzipPath);
    }
});

/**
 * Write `.git/index` in PHP, so the tests need no git process. Stat data is
 * zero and object ids are filler: the reader only looks at entry names.
 *
 * @param  list<string>  $trackedPaths
 * @param  array<string, string>  $extensions  signature => data, written after the entries
 */
function writeGitIndex(string $project, array $trackedPaths, bool $isSha256 = false, array $extensions = []): void
{
    $hashLength = $isSha256 ? 32 : 20;
    $gitDirectory = $project.'/.git';

    if (! is_dir($gitDirectory)) {
        mkdir($gitDirectory);
    }

    file_put_contents($gitDirectory.'/config', $isSha256 ? "[core]\n\trepositoryformatversion = 1\n[extensions]\n\tobjectFormat = sha256\n" : "[core]\n\trepositoryformatversion = 0\n");
    sort($trackedPaths);
    $index = 'DIRC'.pack('N', 2).pack('N', count($trackedPaths));

    foreach ($trackedPaths as $trackedPath) {
        $entry = str_repeat("\0", 40).str_repeat("\x11", $hashLength).pack('n', min(strlen($trackedPath), 0x0FFF)).$trackedPath;
        $index .= $entry.str_repeat("\0", 8 - (strlen($entry) % 8));
    }

    foreach ($extensions as $signature => $data) {
        $index .= $signature.pack('N', strlen($data)).$data;
    }

    file_put_contents($gitDirectory.'/index', $index.substr(hash($isSha256 ? 'sha256' : 'sha1', $index, true), 0, $hashLength));
}

function firstNonLoopbackIpv4(): string
{
    foreach (net_get_interfaces() ?: [] as $interface) {
        foreach ($interface['unicast'] ?? [] as $address) {
            $ip = $address['address'] ?? '';

            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && ! str_starts_with($ip, '127.')) {
                return $ip;
            }
        }
    }

    throw new RuntimeException('No non-loopback IPv4 address is available for the redirect test.');
}

/**
 * @return array{process: resource, pipes: array<int, resource>, port: int, host: string}
 */
function startPhpServer(string $host, string $router): array
{
    $socket = stream_socket_server('tcp://'.$host.':0', $errorNumber, $errorMessage);
    expect($socket)->not->toBeFalse();
    $name = (string) stream_socket_get_name($socket, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    fclose($socket);

    $process = proc_open([PHP_BINARY, '-S', $host.':'.$port, $router], [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    expect($process)->not->toBeFalse();
    stream_set_blocking($pipes[2], false);

    $isReady = false;
    $startupLog = '';

    for ($attempt = 0; $attempt < 50; $attempt++) {
        $startupLog .= (string) stream_get_contents($pipes[2]);

        if (str_contains($startupLog, 'started')) {
            $isReady = true;

            break;
        }

        usleep(20000);
    }

    expect($isReady)->toBeTrue();

    return ['process' => $process, 'pipes' => $pipes, 'port' => $port, 'host' => $host];
}

/**
 * @param  array{process: resource, pipes: array<int, resource>}  $server
 */
function stopPhpServer(array $server): void
{
    proc_terminate($server['process']);
    fclose($server['pipes'][0]);
    fclose($server['pipes'][2]);
    proc_close($server['process']);
}

it('returns the upstream advisory response and announces a single-attempt post', function () {
    $url = 'https://example.test/api/advisories';
    $headers = ['Accept' => 'application/json'];
    $payload = ['packages' => ['example/package']];
    $upstream = new FakeHttpClient([$url => ['advisories' => []]]);
    $notices = [];
    $client = new NotifyingHttpClientService($upstream, function (string $notice) use (&$notices): void {
        $notices[] = $notice;
    });

    expect($client->getJson($url, ['limit' => 5], $headers))->toBe(['advisories' => []])
        ->and($upstream->lastQuery)->toBe(['limit' => 5])
        ->and($upstream->lastHeaders)->toBe($headers)
        ->and($client->postJsonOnce($url, $payload, $headers))->toBe(['advisories' => []])
        ->and($upstream->postedPayloads)->toBe([$payload])
        ->and($upstream->lastPostUrl)->toBe($url)
        ->and($upstream->lastHeaders)->toBe($headers)
        ->and($notices)->toBe(['GET '.$url, 'POST '.$url])
        ->and($upstream->calls)->toBe(2);
});

it('skips malformed lifecycle rows and preserves typed fields in the rows that follow', function () {
    $url = 'https://endoflife.date/api/nodejs.json';
    $client = new FakeHttpClient([$url => [
        'invalid row',
        ['cycle' => 22],
        ['cycle' => '24', 'releaseDate' => '2025-05-06', 'eol' => '2028-04-30', 'support' => '2026-10-20'],
        ['cycle' => '25', 'releaseDate' => false, 'eol' => true, 'support' => 2026, 'lts' => 'yes'],
        ['cycle' => '26', 'lts' => true],
    ]]);
    $service = new EndOfLifeApiService($client, cacheIn(temporaryProject([])));
    $cycles = $service->cycles('nodejs');

    expect(array_column($cycles, 'cycle'))->toBe(['24', '25', '26'])
        ->and($cycles[0]->releaseDate)->toBe('2025-05-06')
        ->and($cycles[0]->securitySupportEndsOn)->toBe('2028-04-30')
        ->and($cycles[0]->activeSupportEndsOn)->toBe('2026-10-20')
        ->and($cycles[0]->isLongTermSupport)->toBeFalse()
        ->and($cycles[1]->releaseDate)->toBeNull()
        ->and($cycles[1]->securitySupportEndsOn)->toBeNull()
        ->and($cycles[1]->activeSupportEndsOn)->toBeNull()
        ->and($cycles[1]->isLongTermSupport)->toBeFalse()
        ->and($cycles[2]->isLongTermSupport)->toBeTrue()
        ->and($client->requests)->toBe(['GET '.$url.' []']);
});

it('falls back to the requested GitHub repository name for partial data without sending an empty token', function (bool $hasEmptyToken) {
    $previousToken = getenv('GITHUB_TOKEN');
    $url = 'https://api.github.com/repos/example/package';
    $client = new FakeHttpClient([$url => ['full_name' => 123, 'pushed_at' => false]]);
    $service = new GitHubRepositoryApiService($client, cacheIn(temporaryProject([])));

    try {
        putenv($hasEmptyToken ? 'GITHUB_TOKEN=' : 'GITHUB_TOKEN');
        $repository = $service->repository('example', 'package');

        expect($repository->fullName)->toBe('example/package')
            ->and($repository->pushedAt)->toBeNull()
            ->and($repository->isArchived)->toBeFalse()
            ->and($client->lastHeaders)->toBe([]);
    } finally {
        putenv($previousToken === false ? 'GITHUB_TOKEN' : 'GITHUB_TOKEN='.$previousToken);
    }
})->with(['empty token' => true, 'absent token' => false]);

it('keeps Packagist advisory cache keys specific to the requested package list', function () {
    $endpoint = 'https://packagist.org/api/security-advisories/';
    $client = new FakeHttpClient([$endpoint => ['advisories' => [
        'example/broken' => 'invalid group',
        'example/package' => [
            ['packageName' => 'example/package'],
            ['advisoryId' => 'ONE', 'packageName' => 'example/package', 'affectedVersions' => false],
        ],
    ]]]);
    $service = new PackagistApiService($client, cacheIn(temporaryProject([])));

    $first = $service->securityAdvisories(['not-a-composer-package', 'example/package', 'example/package']);
    $second = $service->securityAdvisories(['example/other']);
    $repeat = $service->securityAdvisories(['example/package']);

    expect(array_column($first, 'advisoryId'))->toBe(['ONE'])
        ->and($first[0]->affectedVersions)->toBe('')
        ->and(array_column($second, 'advisoryId'))->toBe(['ONE'])
        ->and(array_column($repeat, 'advisoryId'))->toBe(['ONE'])
        ->and($client->requests)->toBe([
            'GET '.$endpoint.' {"packages":["example/package"]}',
            'GET '.$endpoint.' {"packages":["example/other"]}',
        ]);
});

it('returns no Packagist advisories when the upstream collection is not a map', function () {
    $endpoint = 'https://packagist.org/api/security-advisories/';
    $client = new FakeHttpClient([$endpoint => ['advisories' => 'unavailable']]);
    $service = new PackagistApiService($client, cacheIn(temporaryProject([])));

    expect($service->securityAdvisories(['example/package']))->toBe([])
        ->and($client->calls)->toBe(1);
});

it('accepts npm names of exactly 214 characters and keeps numeric version keys as strings', function () {
    $name = str_repeat('n', 214);
    $endpoint = 'https://registry.npmjs.org/'.$name;
    $client = new FakeHttpClient([$endpoint => ['versions' => [1 => [], '2.0.0' => []], 'dist-tags' => ['latest' => 2]]]);
    $service = new NpmRegistryService($client, cacheIn(temporaryProject([])));
    $metadata = $service->metadata($name);

    expect($metadata->versions)->toBe(['1', '2.0.0'])
        ->and($metadata->latestVersion)->toBeNull()
        ->and(fn () => $service->metadata($name.'n'))->toThrow(DataSourceUnavailableException::class, 'Package name is not an npm package name.')
        ->and($client->calls)->toBe(1);
});
