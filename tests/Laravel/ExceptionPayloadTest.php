<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Qiick\Excubia\Laravel\ExceptionPayloadService;

const PAYLOAD_PROJECT_ROOT = '/var/www/shop';

// Fake keys, split so secret scanners do not flag the test file.
const FAKE_STRIPE_KEY = 'sk_'.'live_'.'51HqLyjWDarjtT1zdp7dcXlm2';
const FAKE_GITHUB_TOKEN = 'ghp_'.'A1b2C3d4E5f6G7h8I9j0K1l2M3n4O5p6Q7r8';

/**
 * The repository root plays the project: tests/ is in-app, vendor/ is not.
 */
function repositoryRoot(): string
{
    return dirname(__DIR__, 2);
}

function exceptionFromFirstLine(): RuntimeException
{
    return new RuntimeException('first');
}

function exceptionFromLaterLine(): RuntimeException
{

    return new RuntimeException('second');
}

/**
 * Same function, two throw sites on different lines.
 */
function exceptionFromSameFunction(bool $isLater): RuntimeException
{
    if ($isLater) {

        return new RuntimeException('later');
    }

    return new RuntimeException('earlier');
}

function exceptionFromOtherPath(): RuntimeException
{
    return exceptionFromSameFunction(false);
}

/**
 * @return array<string, mixed>
 */
function capturedGroup(Throwable $exception): array
{
    return ExceptionPayloadService::group($exception, repositoryRoot(), [], ['kind' => 'unknown', 'name' => 'unknown'], 'testing', '2026-11-03T10:00:00Z');
}

it('masks a corpus of real-looking messages so no secret survives', function (string $message, array $secrets, array $kept) {
    $masked = ExceptionPayloadService::mask($message, PAYLOAD_PROJECT_ROOT);

    foreach ($secrets as $secret) {
        expect($masked)->not->toContain($secret);
    }

    foreach ($kept as $fragment) {
        expect($masked)->toContain($fragment);
    }
})->with([
    'email' => ['Customer mario.rossi+shop@example-mail.it already exists', ['mario.rossi', 'example-mail.it'], ['[email]', 'already exists']],
    'JWT' => ['Invalid token eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U', ['eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9', 'dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U'], ['[jwt]']],
    'bearer header' => ['Request failed with Authorization: Bearer 9f8e7d6c5b4a-live-token', ['9f8e7d6c5b4a-live-token'], ['Bearer [token]']],
    'Stripe key' => ['No such customer for key '.FAKE_STRIPE_KEY, [FAKE_STRIPE_KEY], ['[token]']],
    'GitHub token' => ['Bad credentials '.FAKE_GITHUB_TOKEN, [FAKE_GITHUB_TOKEN], ['[token]']],
    'AWS key' => ['The AWS Access Key Id AKIAIOSFODNN7EXAMPLE you provided does not exist', ['AKIAIOSFODNN7EXAMPLE'], ['[token]']],
    'hex secret' => ['Signature mismatch for 3f786850e387550fdab836ed7e6dc881de23001b', ['3f786850e387550fdab836ed7e6dc881de23001b'], ['[token]']],
    'key=value secrets' => ['Login failed: password=hunter2 api_key: abc-def client_secret="s3cr3t"', ['hunter2', 'abc-def', 's3cr3t'], ['password=[masked]', 'api_key: [masked]']],
    'card number' => ['Card 4242 4242 4242 4242 was declined, also 5555-5555-5555-4444 and 378282246310005', ['4242 4242 4242 4242', '5555-5555-5555-4444', '378282246310005'], ['[number]', 'was declined']],
    'long numbers' => ['Order 12345678 for phone 3471234567 not found', ['12345678', '3471234567'], ['Order [number]']],
    'IPv4 and IPv6' => ['Blocked 203.0.113.77 and 2001:db8:85a3::8a2e:370:7334 and fe80::1', ['203.0.113.77', '2001:db8:85a3::8a2e:370:7334', 'fe80::1'], ['[ip]']],
    'UUID' => ['Model not found: 3b241101-e2bb-4255-8caf-4136c566a962', ['3b241101-e2bb-4255-8caf-4136c566a962'], ['[uuid]']],
    'URL with credentials and token' => ['cURL error 28 for https://admin:pa55word@api.example.test/v1/charges?api_key=query-secret&user=7#frag', ['admin', 'pa55word', 'query-secret', 'frag', 'api.example.test'], ['https://[host]/v1/charges?[query]', 'cURL error 28']],
    'host in a URL' => ['cURL error 6 for https://api.internal.corp:8443/v1 and redis://cache.internal.corp', ['api.internal.corp', '8443', 'cache.internal.corp'], ['https://[host]/v1', 'redis://[host]', 'cURL error 6']],
    'host in a phrase' => ['cURL error 6: Could not resolve host: db.internal.corp; php_network_getaddresses: getaddrinfo for redis.internal failed; hostname="queue.internal"', ['db.internal.corp', 'redis.internal', 'queue.internal'], ['resolve host: [host]', 'getaddrinfo for [host] failed', 'hostname="[host]"']],
    'Windows paths' => ['include(C:\\Users\\luca\\app\\storage\\file.php): failed; also D:/Projects/secret-client/notes.txt and \\\\fileserver\\share\\luca\\report.xlsx', ['C:\\Users', 'luca', 'fileserver', 'D:/', 'secret-client'], ['include(file.php)', 'notes.txt', 'report.xlsx']],
    'any Authorization scheme' => ["Rejected Authorization: Token abc123xyz\nProxy-Authorization: Digest username=\"luca\", response=\"6629fae49393a05397450978507c4ef1\"\nheaders ['Authorization' => 'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20261103/eu/s3, Signature=fe5f80f7']", ['abc123xyz', 'luca', '6629fae4', 'AKIDEXAMPLE', 'fe5f80f7', 'Token', 'Digest'], ['Authorization: [masked]', 'Proxy-Authorization: [masked]', "'Authorization' => '[masked]'"]],
    'phone and social security numbers' => ['Call +39 333 123 4567 or +1 (555) 010-9999 for SSN 123-45-6789', ['333 123 4567', '555', '010-9999', '123-45-6789'], ['Call [number] or [number] for SSN [number]']],
    'SQL with values' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'luigi@example.test' for key 'users_email_unique' (Connection: mysql, Host: db.internal, Port: 3306, Database: shop_prod, SQL: insert into users (name) values ('Luigi Verdi'))", ['luigi', 'Luigi Verdi', 'db.internal', 'shop_prod', '3306'], ['SQLSTATE[23000]', 'Duplicate entry ? for key ?', 'Connection: mysql']],
    'PostgreSQL detail' => ["SQLSTATE[23505]: unique constraint violation\nDETAIL: Key (name, phone)=(Sample Person,\n555 010 1234) already exists.", ['Sample Person', '555 010 1234'], ['SQLSTATE[23505]', 'DETAIL: [masked]']],
    'MySQL double quotes' => ['SQLSTATE[HY000]: Incorrect integer value: "Sample Person" for column name', ['Sample Person'], ['SQLSTATE[HY000]', 'Incorrect integer value: ?']],
    'MySQL double quotes inside value' => ['SQLSTATE[HY000]: Incorrect integer value: "Sample "Nickname" Person"', ['Sample', 'Nickname', 'Person'], ['SQLSTATE[HY000]', 'Incorrect integer value: ?']],
    'PHP array dump' => ["Login failed for ['password' => 'hunter2', 'token' => \"tok-123\"]", ['hunter2', 'tok-123'], ["'password' => '[masked]'", "'token' => \"[masked]\""]],
    'quoted value with spaces' => ['Vault rejected secret="correct horse battery" and password: \'two words\'', ['correct', 'horse', 'battery', 'two words'], ['secret="[masked]"', "password: '[masked]'"]],
    'unterminated quoted value' => ["Bad config passphrase='half-written-secret", ['half-written-secret'], ["passphrase='[masked]"]],
    'secret path segment in a URL' => ['cURL error 22 for https://hooks.example.test/services/TABCDEFG/BHIJKLMN/abcdefghijklmnopqrstuvwx', ['abcdefghijklmnopqrstuvwx', 'hooks.example.test'], ['https://[host]/services/TABCDEFG/BHIJKLMN/[masked]']],
    'pw key' => ['Login failed: pw=swordfish', ['swordfish'], ['pw=[masked]']],
    'pw inside ordinary words stays' => ['Timer stopwatch=3 moved upward: 5', [], ['stopwatch=3', 'upward: 5']],
    'secret path segment with dashes and underscores' => ['cURL error 22 for https://hooks.example.test/bot/abcd_efgh-ijkl_mnop-qrst/send', ['abcd_efgh-ijkl_mnop-qrst'], ['https://[host]/bot/[masked]/send']],
    'short key names' => ['SMTP auth failed: pass=hunter2, cookie: laravel_session=abc-session', ['hunter2', 'abc-session'], ['pass=[masked]', 'cookie: [masked]']],
    'absolute paths' => ['file_get_contents(/var/www/shop/storage/app/private/invoice.pdf): Failed to open stream; see /etc/ssl/private/server.key', ['/var/www/shop', '/etc/ssl/private'], ['storage/app/private/invoice.pdf', 'server.key']],
    'PEM private key' => ["login failed\n-----BEGIN RSA PRIVATE KEY-----\nMIIBOgIBAAJBAKj8\n-----END RSA PRIVATE KEY-----", ['BEGIN RSA PRIVATE KEY', 'MIIBOgIBAAJBAKj8'], ['[masked]']],
    'letter-only Stripe key' => ['No such key sk_'.'live_'.'abcdefghijklmnop', ['sk_live_abcdefghijklmnop'], ['[token]']],
    'secret after whitespace' => ['oauth failed client_secret hunter2 and token hunter2isasecret', ['hunter2', 'hunter2isasecret'], ['client_secret [masked]', 'token [masked]']],
    'urlencoded secret and email' => ['login password%3Dhunter2 for mario%40example.test', ['hunter2', 'mario', 'example.test'], ['password=[masked]', '[email]']],
    'unicode email' => ['Unknown user josé@example.test', ['josé', 'example.test'], ['[email]']],
    'US phone without plus' => ['Call 555-010-9999 after lunch', ['555-010-9999'], ['[number]']],
    'AWS secret with slash' => ['key rejected wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY after retry', ['wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'], ['[token]']],
    'quoted host and user' => ['could not translate host name "pg.internal"; connection to server at "pg.internal"; password authentication failed for user "alice"', ['pg.internal', 'alice'], ['[host]', 'user "[masked]"']],
    'host and port' => ['dial tcp redis.internal.corp:6379 failed', ['redis.internal.corp', '6379'], ['[host]']],
    'double-quoted text in a diagnostic without trusted SQL' => ["SQLSTATE[HY000]: \"it's\" as x where email = 'alice@x.com'", ["it's", 'alice@x.com'], ['SQLSTATE[HY000]: ?']],
    'SQL backslash path then email' => ["SQLSTATE[HY000]: path = 'C:\\' and email = 'alice@x.com'", ['alice@x.com', 'C:\\'], ['path = ?']],
    'diagnostic words after token and password' => ['Parse failed: unexpected token SELECT; password authentication failed', [], ['unexpected token SELECT', 'password authentication failed']],
    'single-label host and port' => ['dial tcp redis:6379 failed', ['redis:6379'], ['[host]']],
    'driver apostrophe stays readable' => ["SQLSTATE[42S02]: Base table or view not found: 1146 Can't find table 'shop.users'", ['shop.users'], ["Can't find table"]],
    'letter-only values after compound credential names' => ['oauth failed: client_secret hunter, api_key letmein and access-token opensesame', ['hunter', 'letmein', 'opensesame'], ['client_secret [masked]', 'api_key [masked]', 'access-token [masked]']],
    'diagnostic words after compound credential names stay' => ['config error: api_key is missing and client_secret not set', [], ['api_key is missing', 'client_secret not set']],
    'single-label host after a connection word' => ['php_network_getaddresses failed; connection refused redis:6379; connect to db:5432', ['redis:6379', 'db:5432'], ['connection refused [host]', 'connect to [host]']],
    'command names and offsets stay readable' => ['Failed in command:42 at offset:17', [], ['command:42', 'offset:17']],
    'SQL national and escape strings' => ["SQLSTATE[HY000]: name = N'alice-secret' or note = E'bob\\'s-secret'", ['alice-secret', 'bob'], ['name = ? or note = ?']],
    'MySQL escaped quote then email' => ["SQLSTATE[HY000]: name = 'it\\'s-secret' and email = 'alice@x.com'", ["it\\'s-secret", 'alice@x.com'], ['name = ?']],
]);

it('keeps class names, method calls and short numbers readable', function () {
    $message = 'Call to undefined method App\\Models\\Feed::add() on line 1234 with status 404';

    expect(ExceptionPayloadService::mask($message, PAYLOAD_PROJECT_ROOT))->toBe($message);
});

it('keeps namespaces, dates and Bearer placeholders readable next to the new masks', function () {
    $message = 'App\\Jobs\\SyncHost::handle() failed on 2026-11-03 at 10:15 after Authorization: Bearer [token] with host: [masked]';

    expect(ExceptionPayloadService::mask($message, PAYLOAD_PROJECT_ROOT))->toBe($message);
});

it('applies the user mask patterns before the built-in masks', function () {
    expect(ExceptionPayloadService::mask('Order ORD-77 failed for VIP Luigi', PAYLOAD_PROJECT_ROOT, ['/ORD-[0-9]+/', '/VIP \\w+/']))
        ->toBe('Order [masked] failed for [masked]');
});

it('preserves diagnostic text around redacted connections and credentials', function (string $message, string $expected) {
    expect(ExceptionPayloadService::mask($message, PAYLOAD_PROJECT_ROOT.'/'))->toBe($expected);
})->with([
    'driver connection fields' => ['Socket: local-socket, Database: shop, Port: 3306)', 'Socket: [masked], Database: [masked], Port: [masked])'],
    'basic authorization' => ['Authorization: Basic dGVzdDpzYW1wbGU=', 'Authorization: Basic [token]'],
    'dotted host' => ['Dial cache.example.test:6380 failed', 'Dial [host] failed'],
    'url with path and fragment' => ['GET https://api.example.test/v1#details', 'GET https://[host]/v1?[query]'],
    'url without path' => ['GET https://api.example.test', 'GET https://[host]'],
    'embedded SQL without a diagnostic prefix' => ["SQL: select 'sample'", 'SQL: [masked]'],
    'driver details without a SQLSTATE' => ["query failed\nDETAIL: row data\nSQL: select 'sample'", "query failed\nDETAIL: [masked] SQL: [masked]"],
    'project and neighbouring paths' => ['Open /var/www/shop/storage/orders.csv or /opt/example/external.csv', 'Open storage/orders.csv or external.csv'],
]);

it('bounds incoming and expanded exception diagnostics at 8192 bytes', function () {
    $diagnostic = str_pad('Started', 8192);
    $expanded = str_repeat('x', 1024);

    expect(ExceptionPayloadService::mask($diagnostic, PAYLOAD_PROJECT_ROOT))->toBe('Started'.str_repeat(' ', 992).'…')
        ->and(ExceptionPayloadService::mask($diagnostic.' ', PAYLOAD_PROJECT_ROOT))->toBe('[masked]')
        ->and(ExceptionPayloadService::mask($expanded, PAYLOAD_PROJECT_ROOT, ['/x/']))->toBe(str_repeat('[masked]', 124).'[masked…')
        ->and(ExceptionPayloadService::mask($expanded.'x', PAYLOAD_PROJECT_ROOT, ['/x/']))->toBe('[masked]');
});

it('redacts absolute filesystem paths in exception payloads', function (string $message, string $expected) {
    expect(ExceptionPayloadService::mask($message, PAYLOAD_PROJECT_ROOT))->toBe($expected);
})->with([
    'file URL outside the project' => ['Open file:///opt/example/orders.csv', 'Open orders.csv'],
    'file URL appended to an error label' => ['Missing:file:///opt/example/orders.csv', 'Missing:orders.csv'],
    'file URL inside the project' => ['Open file:///var/www/shop/storage/orders.csv', 'Open storage/orders.csv'],
    'single slash file URL' => ['Open file:/opt/example/orders.csv', 'Open orders.csv'],
    'file URL with an authority and suffix' => ['Open FILE://files.example.test/opt/example/orders.csv?mode=read#top', 'Open orders.csv?[query]'],
    'file URL with an authority only' => ['Open file://files.example.test', 'Open file://[host]'],
    'file URL with a Windows drive' => ['Open file:///C:/Example/Storage/orders.csv', 'Open orders.csv'],
    'file URL with a Windows path' => ['Open file:C:\\Example\\Storage\\orders.csv', 'Open orders.csv'],
    'file URL with encoded separators' => ['Open file:///opt%2Fexample%5Corders.csv', 'Open orders.csv'],
    'file URL starting with an encoded slash' => ['Open file:%2fopt%2Fexample%2Forders.csv', 'Open orders.csv'],
    'file URL starting with an encoded backslash' => ['Open file:C:%5CExample%5CStorage%5Corders.csv', 'Open orders.csv'],
    'file URL with an encoded path after its authority' => ['Open file://files.example.test%2Fopt%2Fexample%2Forders.csv', 'Open orders.csv'],
    'root-level file URL' => ['Open file:/orders.csv', 'Open orders.csv'],
    'ambiguous single segments' => ['GET /login returned 404 near /etc', 'GET /login returned 404 near /etc'],
    'file in the project root' => ['Open /var/www/shop/orders.csv', 'Open orders.csv'],
    'project root by itself' => ['Open "/var/www/shop"', 'Open ""'],
    'absolute path with a similar root' => ['Open /var/www/shopping/orders.csv', 'Open orders.csv'],
    'file URL with a similar root' => ['Open file:///var/www/shopping/orders.csv', 'Open orders.csv'],
    'repeated leading slashes' => ['Open //opt/example/orders.csv', 'Open orders.csv'],
    'web URL' => ['GET https://api.example.test/v1/orders', 'GET https://[host]/v1/orders'],
    'web URL with an IPv6 host' => ['GET http://[::1]/orders', 'GET http://[host]/orders'],
]);

it('removes file URL directories from the message recorded for an exception group', function () {
    $group = capturedGroup(new RuntimeException('Open file:///opt/example/orders.csv'));

    expect($group['message'])->toBe('Open orders.csv');
});

it('truncates long messages', function () {
    expect(ExceptionPayloadService::mask(str_repeat('word ', 1000), PAYLOAD_PROJECT_ROOT))
        ->toBe(str_repeat('word ', 199).'word…');
});

it('discards a 140 KiB message within the exception handler budget', function () {
    $message = str_pad('Background task failed. ', 140 * 1024, 'Processing a record. ');
    $startedAt = hrtime(true);
    $masked = ExceptionPayloadService::mask($message, PAYLOAD_PROJECT_ROOT);
    $elapsedNanoseconds = hrtime(true) - $startedAt;

    expect($masked)->toBe(ExceptionPayloadService::MASKED)
        ->and($elapsedNanoseconds)->toBeLessThan(250_000_000);
});

it('rebuilds query errors from the SQL without bindings and without connection details', function () {
    $exception = new QueryException('mysql', 'select * from users where email = ? and token = ?', ['anna@example.test', 'binding-secret'], new PDOException('SQLSTATE[HY000]: General error'));

    $message = capturedGroup($exception)['message'];

    expect($message)->toBe('SQLSTATE[HY000]: General error (Connection: mysql, SQL: select * from users where email = ? and token = ?)');
});

it('masks inline literals in the SQL of query errors', function () {
    $exception = new QueryException('pgsql', 'select * from orders where user_id = 1234 and token = 0x5f3a9c and note = $$inline-secret$$', [], new PDOException('SQLSTATE[HY000]: General error'));

    expect(capturedGroup($exception)['message'])->toBe('SQLSTATE[HY000]: General error (Connection: pgsql, SQL: select * from orders where user_id = ? and token = ? and note = ?)');
});

it('preserves quoted SQL identifiers after redacting the driver diagnostic', function (string $driverName) {
    config(['database.connections.reporting' => ['driver' => $driverName]]);
    $sql = 'select * from "users" where "email" = ?';
    $driver = new PDOException('SQLSTATE[HY000]: Invalid input: "Sample Person"');
    $exception = new QueryException('reporting', $sql, ['sample@example.test'], $driver);

    expect(capturedGroup($exception)['message'])->toBe('SQLSTATE[HY000]: Invalid input: ? (Connection: reporting, SQL: '.$sql.')');
})->with(['pgsql', 'sqlite']);

it('uses the configured MySQL modes when rebuilding SQL from a query exception', function (array $modes, string $expectedSql) {
    config(['database.connections.reporting' => ['driver' => 'mysql', 'modes' => $modes]]);
    $exception = new QueryException('reporting', 'select "display_name" from users', [], new PDOException('SQLSTATE[HY000]: General error'));

    expect(capturedGroup($exception)['message'])->toContain('SQL: '.$expectedSql.')');
})->with([
    'default quoting' => [[], 'select ? from users'],
    'ANSI_QUOTES' => [['ANSI_QUOTES'], 'select "display_name" from users'],
]);

it('discards ambiguous quoted SQL when the query connection has no known driver', function () {
    $exception = new QueryException('unknown', 'select "Sample Person"', [], new PDOException('SQLSTATE[HY000]: General error'));

    expect(capturedGroup($exception)['message'])->toBe('SQLSTATE[HY000]: General error (Connection: unknown, SQL: [masked])');
});

it('keeps bounded query diagnostics and discards the whole message above the byte limit', function () {
    config(['database.connections.reporting' => ['driver' => 'sqlite']]);
    $sql = 'select ?';
    $connection = 'reporting';
    $diagnostic = str_pad('Query failed', 8192 - strlen($connection) - strlen($sql));

    expect(capturedGroup(new QueryException($connection, $sql, ['sample'], new RuntimeException($diagnostic)))['message'])
        ->toBe('Query failed'.str_repeat(' ', 987).'…')
        ->and(capturedGroup(new QueryException($connection, $sql, ['sample'], new RuntimeException($diagnostic.' ')))['message'])
        ->toBe('[masked]');
});

it('masks driver diagnostics without a SQLSTATE while retaining the SQL identifiers', function () {
    config(['database.connections.reporting' => ['driver' => 'pgsql']]);
    $exception = new QueryException(
        'reporting',
        'select "account" from "ledger" where id = ?',
        [42],
        new RuntimeException("Driver error: \"sample\"\nDETAIL: private row"),
    );

    expect(capturedGroup($exception)['message'])
        ->toBe('Driver error: ? (Connection: reporting, SQL: select "account" from "ledger" where id = ?)');
});

it('keeps binding values out of the message when multiple exceptions wrap a query failure', function () {
    $query = new QueryException('mysql', 'insert into users (name, phone) values (?, ?)', ['Sample Person', '555 010 1234'], new PDOException('SQLSTATE[HY000]: General error'));
    $import = new RuntimeException('Import failed: '.$query->getMessage(), previous: $query);
    $exception = new RuntimeException('Sync failed: '.$import->getMessage(), previous: $import);
    $group = capturedGroup($exception);

    expect($group['message'])->toBe('SQLSTATE[HY000]: General error (Connection: mysql, SQL: insert into users (name, phone) values (?, ?))')
        ->and($group['previous'])->toBe([RuntimeException::class, QueryException::class, PDOException::class]);
});

it('redacts copied SQL when the wrapper has no underlying query exception', function () {
    $query = new QueryException('mysql', 'insert into users (name) values (?)', ['Sample Person'], new PDOException('SQLSTATE[HY000]: General error'));
    $exception = new RuntimeException('Import failed: '.$query->getMessage());

    expect(capturedGroup($exception)['message'])->toBe('Import failed: SQLSTATE[HY000]: General error (Connection: mysql, SQL: [masked]');
});

it('keeps the fingerprint across line-number changes in the same code path', function () {
    $first = capturedGroup(exceptionFromSameFunction(false));
    $later = capturedGroup(exceptionFromSameFunction(true));

    expect($first['frames'][0]['line'])->not->toBe($later['frames'][0]['line'])
        ->and($first['fingerprint'])->toBe($later['fingerprint'])
        ->and($first['fingerprint'])->toMatch('/^[0-9a-f]{64}$/');
});

it('gives different code paths and different classes different fingerprints', function () {
    $direct = capturedGroup(exceptionFromSameFunction(false));
    $viaOtherPath = capturedGroup(exceptionFromOtherPath());
    $otherFunction = capturedGroup(exceptionFromFirstLine());
    $laterFunction = capturedGroup(exceptionFromLaterLine());
    $frames = ExceptionPayloadService::frames(exceptionFromFirstLine(), repositoryRoot());

    expect($viaOtherPath['fingerprint'])->not->toBe($direct['fingerprint'])
        ->and($otherFunction['fingerprint'])->not->toBe($laterFunction['fingerprint'])
        ->and(ExceptionPayloadService::fingerprint(LogicException::class, $frames))->not->toBe(ExceptionPayloadService::fingerprint(RuntimeException::class, $frames));
});

it('ignores vendor frames in the fingerprint and falls back to the top frame without in-app frames', function () {
    $appFrame = ['file' => 'app/Service.php', 'line' => 10, 'function' => 'App\\Service::run', 'inApp' => true];
    $vendorFrame = ['file' => 'vendor/laravel/framework/src/Pipeline.php', 'line' => 20, 'function' => 'Illuminate\\Pipeline::handle', 'inApp' => false];
    $otherVendorFrame = ['file' => 'vendor/laravel/framework/src/Router.php', 'line' => 30, 'function' => 'Illuminate\\Router::dispatch', 'inApp' => false];

    expect(ExceptionPayloadService::fingerprint('E', [$appFrame, $vendorFrame]))->toBe(ExceptionPayloadService::fingerprint('E', [$appFrame, $otherVendorFrame]))
        ->and(ExceptionPayloadService::fingerprint('E', [$vendorFrame, $otherVendorFrame]))->toBe(ExceptionPayloadService::fingerprint('E', [$vendorFrame]))
        ->and(ExceptionPayloadService::fingerprint('E', [$vendorFrame]))->not->toBe(ExceptionPayloadService::fingerprint('E', [$otherVendorFrame]));
});

it('sends frames with relative paths, lines and function names only', function () {
    $secretArgument = 'argument-secret-'.bin2hex(random_bytes(4));
    $localSecret = 'local-secret-'.bin2hex(random_bytes(4));
    $throwing = function (string $argument) use ($localSecret): RuntimeException {
        $local = $localSecret;

        return new RuntimeException('failed', previous: new LogicException('previous-message-secret'));
    };
    $group = capturedGroup($throwing($secretArgument));
    $encoded = json_encode($group, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $first = $group['frames'][0];

    expect($first['file'])->toBe('tests/Laravel/ExceptionPayloadTest.php')
        ->and($first['inApp'])->toBeTrue()
        ->and($first['line'])->toBeInt()
        ->and($group['previous'])->toBe([LogicException::class]);

    foreach ($group['frames'] as $frame) {
        expect(array_keys($frame))->toBe(['file', 'line', 'function', 'inApp']);

        if (is_string($frame['file']) && str_starts_with($frame['file'], 'vendor/')) {
            expect($frame['inApp'])->toBeFalse();
        }
    }

    foreach ([repositoryRoot(), $secretArgument, $localSecret, 'previous-message-secret', '"args"'] as $forbidden) {
        expect($encoded)->not->toContain($forbidden);
    }
});

it('strips absolute paths from anonymous classes, closures and files outside the project', function () {
    $anonymous = new class('anonymous') extends RuntimeException {};
    $group = capturedGroup($anonymous);
    $outside = ExceptionPayloadService::frames(new RuntimeException('x'), '/somewhere/else');

    expect($group['class'])->toBe('RuntimeException@anonymous')
        ->and(json_encode($group, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->not->toContain(repositoryRoot())
        ->and($outside[0])->toMatchArray(['file' => 'ExceptionPayloadTest.php', 'inApp' => false]);

    foreach ($group['frames'] as $frame) {
        expect((string) $frame['function'])->not->toMatch('/\{closure:[^}]*:\d+\}/');
    }
});

it('retains the first five cause classes and at most fifty frames', function () {
    $cause = new RuntimeException('root');

    for ($depth = 0; $depth < 6; $depth++) {
        $cause = new LogicException('wrapper', previous: $cause);
    }

    $capture = static function (int $depth) use (&$capture, $cause): array {
        if ($depth === 0) {
            return capturedGroup(new RuntimeException('job failed', previous: $cause));
        }

        return $capture($depth - 1);
    };
    $group = $capture(55);

    expect($group['previous'])->toBe(array_fill(0, 5, LogicException::class))
        ->and($group['frames'])->toHaveCount(50)
        ->and($group['frames'][0]['file'])->toBe('tests/Laravel/ExceptionPayloadTest.php');
});

it('keeps merge order and skips entries with a missing required field', function () {
    $first = capturedGroup(exceptionFromFirstLine());
    $otherEnvironment = [...$first, 'environment' => 'staging'];
    $invalidGroups = [];

    foreach (['class', 'fingerprint', 'message', 'frames', 'context', 'count', 'firstSeen', 'lastSeen'] as $requiredField) {
        $invalid = $first;
        unset($invalid[$requiredField]);
        $invalidGroups[] = $invalid;
    }

    expect(ExceptionPayloadService::merge([...$invalidGroups, $first, $otherEnvironment]))
        ->toBe([$first, $otherEnvironment]);
});

it('merges groups with the same fingerprint, context and environment', function () {
    $first = capturedGroup(exceptionFromFirstLine());
    $again = [...$first, 'count' => 2, 'firstSeen' => '2026-11-03T09:00:00Z', 'lastSeen' => '2026-11-03T11:00:00Z', 'message' => 'later message'];
    $otherContext = [...$first, 'context' => ['kind' => 'job', 'name' => 'App\\Jobs\\Sync']];

    $merged = ExceptionPayloadService::merge([$first, $again, $otherContext, ['not' => 'a group']]);

    expect($merged)->toHaveCount(2)
        ->and($merged[0])->toMatchArray(['count' => 3, 'firstSeen' => '2026-11-03T09:00:00Z', 'lastSeen' => '2026-11-03T11:00:00Z', 'message' => 'first'])
        ->and($merged[1]['context'])->toBe(['kind' => 'job', 'name' => 'App\\Jobs\\Sync']);
});
