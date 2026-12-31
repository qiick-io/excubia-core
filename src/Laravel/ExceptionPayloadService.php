<?php

declare(strict_types=1);

namespace Qiick\Excubia\Laravel;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Turns a captured exception into one exception group of
 * `docs/exception-schema.json`, and merges groups. Query masking reads the
 * connection configuration to apply the driver's SQL quoting rules.
 *
 * Masking (D17) runs before anything is written to the buffer: the message
 * is scrubbed, stack frames keep only a project-relative file, a line and a
 * `Class::method` name (never arguments or local variables), and absolute
 * paths become relative to the project (or a bare file name outside it).
 *
 * Fingerprint: sha256 of the exception class and the in-app frames as
 * `file|function` lines, without line numbers, so an edit that only moves
 * code keeps the group. Vendor frames are ignored; with no in-app frame the
 * top frame is used.
 *
 * @internal
 */
final class ExceptionPayloadService
{
    /** @internal */
    public const MAX_MESSAGE_LENGTH = 1000;

    /** @internal */
    private const MAX_MASK_INPUT_BYTES = 8192;

    /** @internal */
    public const MAX_FRAMES = 50;

    /** @internal */
    public const MAX_PREVIOUS = 5;

    /** @internal */
    public const MASKED = '[masked]';

    /**
     * Built-in masks, in order. Placeholders contain no digits, so a later
     * rule never matches an earlier placeholder.
     *
     * @var array<string, string>
     *
     * @internal
     */
    private const MASKS = [
        // Database connection details that Laravel appends to query errors.
        '/\b(Host|Socket|Database|Port): [^,)]*/' => '$1: [masked]',
        // PEM blocks, including ones that span several lines.
        '/-----BEGIN [A-Z0-9 ]+-----.*?-----END [A-Z0-9 ]+-----/s' => self::MASKED,
        '/\beyJ[\w-]+\.[\w-]+\.[\w-]*/' => '[jwt]',
        '/\b(Bearer|Basic)\s+[^\s,;\'"]+/i' => '$1 [token]',
        // Any other scheme after an Authorization header (`Token`, `Digest`, `AWS4-HMAC-SHA256 …`): masked whole, to the closing quote or the end of the line.
        '/\b((?:Proxy-)?Authorization["\']?\s*+(?:=>|[:=])\s*+)(?:(["\'])(?!(?:Bearer|Basic)\s|\[)[^\n"\']*\2?|(?!(?:Bearer|Basic)\s|\[)[^\n]+)/i' => '$1$2[masked]$2',
        // Host names in error phrases (`Could not resolve host: db.internal`, `getaddrinfo for db.internal`, `server at "pg.internal"`).
        '/\b(resolve host\s*:?\s*|host(?:name)?\s*[:=]\s*|getaddrinfo for\s+|translate host name\s+|server at\s+)(["\']?)[a-z0-9][\w-]*(?:\.[\w-]+)*/i' => '$1$2[host]',
        // Quoted database user names (`password authentication failed for user "alice"`).
        '/\b((?:database )?user(?: name)?\s+)(["\'])[^"\']+\2/i' => '$1$2[masked]$2',
        // Bare dotted `host:port` forms that are not part of a URL.
        '/(?<![:\w.\/])(?:[a-z0-9](?:[\w-]*[a-z0-9])?\.)+[a-z]{2,}:\d{2,5}\b/i' => '[host]',
        // Single-label `host:port` only after a connection word (`dial tcp redis:6379`, `connect to db:5432`), so `command:42` and `offset:42` stay readable.
        '/\b((?:tcp|udp|connect(?:ion|ing|ed)?(?:\s+(?:to|refused))?|server(?:\s+at)?|host|address|endpoint)\s+)(["\']?)[a-z][a-z0-9_-]*:\d{2,5}\b/i' => '$1$2[host]',
        // `key=value`, `key: value` and `'key' => 'value'`; a quoted value is masked whole, spaces included.
        '/\b([\w-]*(?:pass|pwd|(?<![a-z])pw|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|auth|signature|credentials?|cookie|session|dsn)[\w-]*)(["\']?\s*(?:=>|[=:])\s*)(?:(["\'])(?![\[?])[^"\'\n]*\3?|(?!(?:Bearer|Basic)\b|\[|\?|>)[^\s"\',;&)]+)/i' => '$1$2$3[masked]$3',
        // Compound credential names followed by whitespace: any value, letters only too (`client_secret hunter`), unless it is a diagnostic word.
        '/\b((?:client|app|consumer|secret|api|access|private|auth|refresh|bearer)[_-]?(?:secret|key|token)\s+)(?!(?:is|was|are|not|missing|invalid|expired|required|must|cannot|has|have|for|and|or|the|of|in|on|to|from|with|without)\b)(?![\[=:])[^\s,;]+/i' => '$1[masked]',
        // Plain key words followed by whitespace and a value that looks like a secret (has a digit).
        // Letter-only diagnostics such as `unexpected token SELECT` and `password authentication failed` stay.
        '/\b((?:password|passwd|secret|token)\s+)(?![\[=:])(?=[^\s,;]*\d)[^\s,;]+/i' => '$1[masked]',
        '/[\w.%+\-\p{L}]+@[\w\-]+(?:\.[\w\-]+)+/u' => '[email]',
        '/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/' => '[ip]',
        '/(?<![\w:])(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){0,6}[0-9a-f]{0,4}::(?:[0-9a-f]{1,4}:){0,6}[0-9a-f]{0,4})(?![\w:(])/i' => '[ip]',
        '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i' => '[uuid]',
        '/\b[0-9a-f]{32,}\b/i' => '[token]',
        // Stripe-style keys, including letter-only secrets after the prefix.
        '/\b[sr]k_(?:live|test)_[A-Za-z0-9]+\b/' => '[token]',
        // API-key-like: 20+ letters and digits mixed (Stripe, AWS, GitHub, base64 segments). `/` is allowed so AWS secrets stay covered.
        '/(?<![\w+\-\/])(?=[\w+\-\/]*\d)(?=[\w+\-\/]*[a-z])[\w+\-\/]{20,}={0,2}(?![\w+\-\/=])/i' => '[token]',
        // Phone-like: `+` and 8 or more digits with separators; US numbers without `+`; US social security numbers.
        '/(?<![\w+])\+\d(?:[ .()-]*\d){7,}/' => '[number]',
        '/(?<![\w+])(?:\+?1[ .-]?)?\(?\d{3}\)?[ .-]\d{3}[ .-]\d{4}(?!\d)/' => '[number]',
        '/(?<![\w-])\d{3}-\d{2}-\d{4}(?![\w-])/' => '[number]',
        // Card-like: 13 to 19 digits, optionally grouped by spaces or dashes.
        '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/' => '[number]',
        // Any other number longer than four digits (ids, phone numbers, amounts).
        '/(?<!SQLSTATE\[)\d{5,}/' => '[number]',
    ];

    /**
     * Mask free-form exception text before it reaches a telemetry buffer.
     *
     * @param  list<string>  $extraPatterns  validated by ExceptionConfigurationData
     *
     * @internal
     */
    public static function mask(string $message, string $basePath, array $extraPatterns = []): string
    {
        return mb_strimwidth(self::maskDiagnostic($message, $basePath, $extraPatterns), 0, self::MAX_MESSAGE_LENGTH, '…');
    }

    /**
     * SQL embedded in diagnostic text can contain bindings without quotes.
     * Only the SQL obtained directly from a QueryException may be retained.
     *
     * @param  list<string>  $extraPatterns
     *
     * @internal
     */
    private static function maskDiagnostic(string $message, string $basePath, array $extraPatterns, bool $isDriverDiagnostic = false): string
    {
        if (strlen($message) > self::MAX_MASK_INPUT_BYTES) {
            return self::MASKED;
        }

        $hasEmbeddedSql = preg_match('/\bSQL:/i', $message, $markers, PREG_OFFSET_CAPTURE) === 1;
        $diagnostic = $hasEmbeddedSql ? substr($message, 0, $markers[0][1]) : $message;
        $isDatabaseDiagnostic = $isDriverDiagnostic || $hasEmbeddedSql || stripos($diagnostic, 'SQLSTATE') !== false;
        $masked = self::maskText($diagnostic, $basePath, $extraPatterns, $isDatabaseDiagnostic);

        return $hasEmbeddedSql ? ltrim(rtrim($masked).' SQL: '.self::MASKED) : $masked;
    }

    /**
     * Bound regex work in the host's exception handler. Cutting an
     * oversized input can break a redaction match, so discard it whole.
     *
     * @param  list<string>  $extraPatterns
     *
     * @internal
     */
    private static function maskText(string $message, string $basePath, array $extraPatterns, bool $isDatabaseDiagnostic = false): string
    {
        if (strlen($message) > self::MAX_MASK_INPUT_BYTES) {
            return self::MASKED;
        }

        foreach ($extraPatterns as $pattern) {
            $message = preg_replace($pattern, self::MASKED, $message) ?? self::MASKED;

            if (strlen($message) > self::MAX_MASK_INPUT_BYTES) {
                return self::MASKED;
            }
        }

        if ($isDatabaseDiagnostic) {
            // PostgreSQL DETAIL can contain entire rows and can span several lines.
            $message = preg_replace('/\bDETAIL:.*\z/is', 'DETAIL: '.self::MASKED, $message) ?? self::MASKED;
            // Drivers can include literal quotes inside a double-quoted value.
            $message = preg_replace('/".*\z/s', '?', $message) ?? self::MASKED;
            $message = RuntimeCollectorService::maskSqlQuotes($message);
        }

        // A file URI carries a filesystem path. Remove its authority and
        // normalize separators before applying the ordinary path rules.
        $message = preg_replace_callback(
            '#\bfile:(?://(?:(?!%2f|%5c)[^\\\\/\s?\#\'"])*+)?+(?<path>(?:[a-z]:)?(?:[\\\\/]|%2f|%5c)[^\s?\#\'"]*)(?<suffix>[?\#][^\s\'"]*)?#i',
            static fn (array $matches): string => ltrim(self::relativePaths(str_ireplace(['%2f', '%5c', '\\'], '/', $matches['path']), $basePath), '/')
                .(isset($matches['suffix']) ? '?[query]' : ''),
            $message,
        ) ?? self::MASKED;
        $message = self::relativePaths($message, $basePath);
        $message = str_ireplace(['%3D', '%40'], ['=', '@'], $message);
        $message = preg_replace_callback(
            '#\b([a-z][a-z0-9+.-]*://)(?:[^\s/@\'"]+@)?([^\s?\#\'"]*)([?\#][^\s\'"]*)?#i',
            static fn (array $matches): string => $matches[1].self::withoutPathSecrets(self::withoutHost($matches[2])).(isset($matches[3]) && $matches[3] !== '' ? '?[query]' : ''),
            $message,
        ) ?? self::MASKED;

        foreach (self::MASKS as $pattern => $replacement) {
            $message = preg_replace($pattern, $replacement, $message) ?? self::MASKED;
        }

        return $message;
    }

    /**
     * The stack, innermost first: the throw site, then each caller. Each
     * frame is the file and line where the code ran and the function it
     * ran in; no arguments, no local variables.
     *
     * @return list<array{file: string|null, line: int|null, function: string|null, inApp: bool}>
     *
     * @internal
     */
    public static function frames(Throwable $throwable, string $basePath): array
    {
        $trace = $throwable->getTrace();
        $locations = [['file' => $throwable->getFile(), 'line' => $throwable->getLine()], ...$trace];
        $frames = [];

        foreach (array_slice($locations, 0, self::MAX_FRAMES) as $index => $location) {
            $caller = $trace[$index] ?? null;
            $function = null;

            if ($caller !== null) {
                $class = isset($caller['class']) ? self::className($caller['class']).'::' : '';
                $function = self::functionName($class.$caller['function'], $basePath);
            }

            $absoluteFile = isset($location['file']) && $location['file'] !== '' ? $location['file'] : null;
            $file = $absoluteFile === null ? null : self::relativeFile($absoluteFile, $basePath);

            $frames[] = [
                'file' => $file,
                'line' => $location['line'] ?? null,
                'function' => $function,
                'inApp' => $absoluteFile !== null && self::isInsideProject($absoluteFile, $basePath) && ! str_starts_with((string) $file, 'vendor/'),
            ];
        }

        return $frames;
    }

    /**
     * @param  list<array{file: string|null, line: int|null, function: string|null, inApp: bool}>  $frames
     *
     * @internal
     */
    public static function fingerprint(string $class, array $frames): string
    {
        $inAppFrames = array_values(array_filter($frames, static fn (array $frame): bool => $frame['inApp']));
        $grouping = $inAppFrames === [] ? array_slice($frames, 0, 1) : $inAppFrames;
        $lines = array_map(static fn (array $frame): string => ($frame['file'] ?? '').'|'.($frame['function'] ?? ''), $grouping);

        return hash('sha256', $class."\n".implode("\n", $lines));
    }

    /**
     * One occurrence as an exception group with `count` 1.
     *
     * @param  list<string>  $extraPatterns
     * @param  array{kind: string, name: string}  $context
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function group(Throwable $throwable, string $basePath, array $extraPatterns, array $context, string $environment, string $seenAt): array
    {
        $class = self::className($throwable::class);
        $frames = self::frames($throwable, $basePath);
        $previous = [];

        for ($cause = $throwable->getPrevious(); $cause !== null && count($previous) < self::MAX_PREVIOUS; $cause = $cause->getPrevious()) {
            $previous[] = self::className($cause::class);
        }

        return [
            'class' => $class,
            'fingerprint' => self::fingerprint($class, $frames),
            'message' => self::maskedMessage($throwable, $basePath, $extraPatterns),
            'frames' => $frames,
            'previous' => $previous,
            'context' => ['kind' => $context['kind'], 'name' => self::mask($context['name'], $basePath, $extraPatterns)],
            'environment' => $environment,
            'count' => 1,
            'firstSeen' => $seenAt,
            'lastSeen' => $seenAt,
        ];
    }

    /**
     * Groups with the same fingerprint, context and environment become one:
     * counts add up, `firstSeen` / `lastSeen` widen, and the first group's
     * message and frames are kept. Entries that are not groups are skipped.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     *
     * @internal
     */
    public static function merge(array $groups): array
    {
        $merged = [];

        foreach ($groups as $group) {
            if (! self::isGroup($group)) {
                continue;
            }

            $key = self::mergeKey($group);
            $merged[$key] = isset($merged[$key]) ? self::combine($merged[$key], $group) : $group;
        }

        return array_values($merged);
    }

    /**
     * @param  array<string, mixed>  $group
     *
     * @internal
     */
    public static function mergeKey(array $group): string
    {
        return json_encode([$group['fingerprint'] ?? null, $group['context'] ?? null, $group['environment'] ?? null], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $into
     * @param  array<string, mixed>  $from
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function combine(array $into, array $from): array
    {
        $into['count'] = (is_int($into['count'] ?? null) ? $into['count'] : 0) + (is_int($from['count'] ?? null) ? $from['count'] : 0);
        $into['firstSeen'] = min((string) ($into['firstSeen'] ?? ''), (string) ($from['firstSeen'] ?? ''));
        $into['lastSeen'] = max((string) ($into['lastSeen'] ?? ''), (string) ($from['lastSeen'] ?? ''));

        return $into;
    }

    /**
     * @param  array<string, mixed>  $group
     *
     * @internal
     */
    private static function isGroup(array $group): bool
    {
        return is_string($group['class'] ?? null)
            && is_string($group['fingerprint'] ?? null)
            && is_string($group['message'] ?? null)
            && is_array($group['frames'] ?? null)
            && is_array($group['context'] ?? null)
            && is_int($group['count'] ?? null)
            && is_string($group['firstSeen'] ?? null)
            && is_string($group['lastSeen'] ?? null);
    }

    /**
     * Wrappers can copy all or part of the interpolated query and bindings.
     * Scrub the driver diagnostic separately so its quote masks leave the
     * identifiers in the parameterized SQL intact.
     *
     * @param  list<string>  $extraPatterns
     *
     * @internal
     */
    private static function maskedMessage(Throwable $throwable, string $basePath, array $extraPatterns): string
    {
        $queryException = null;

        for ($cause = $throwable; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $queryException = $cause;
            }
        }

        if ($queryException === null) {
            return self::mask($throwable->getMessage(), $basePath, $extraPatterns);
        }

        $driverMessage = $queryException->getPrevious()?->getMessage() ?? '';
        $connectionName = $queryException->getConnectionName();
        $sql = $queryException->getSql();

        if (strlen($driverMessage) + strlen($connectionName) + strlen($sql) > self::MAX_MASK_INPUT_BYTES) {
            return self::MASKED;
        }

        $connectionConfiguration = config('database.connections.'.$connectionName);
        $connectionConfiguration = is_array($connectionConfiguration) ? $connectionConfiguration : [];
        $driver = $connectionConfiguration['driver'] ?? null;
        $isKnownDialect = in_array($driver, ['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv'], true);

        // A missing dialect cannot distinguish quoted identifiers from values.
        $sql = ! $isKnownDialect && strpbrk($sql, '"`') !== false
            ? self::MASKED
            : RuntimeCollectorService::maskSql($sql, is_string($driver) ? $driver : null, RuntimeCollectorService::sqlModes($connectionConfiguration));
        $driverMessage = self::maskDiagnostic($driverMessage, $basePath, $extraPatterns, isDriverDiagnostic: true);
        $connectionName = self::maskText($connectionName, $basePath, $extraPatterns);
        $sql = self::maskText($sql, $basePath, $extraPatterns);

        return mb_strimwidth($driverMessage.' (Connection: '.$connectionName.', SQL: '.$sql.')', 0, self::MAX_MESSAGE_LENGTH, '…');
    }

    /**
     * Anonymous classes carry the absolute file path in their name; keep
     * only `Parent@anonymous`. Runtime aggregates use it for job, mailable
     * and notification classes.
     *
     * @internal
     */
    public static function className(string $class): string
    {
        $position = strpos($class, '@anonymous');

        return $position === false ? $class : substr($class, 0, $position + strlen('@anonymous'));
    }

    /**
     * PHP 8.4 closure names hold a file or method and a line
     * (`{closure:App\Foo::bar():12}`); the line goes, a path becomes relative.
     *
     * @internal
     */
    private static function functionName(string $function, string $basePath): string
    {
        return preg_replace_callback(
            '/\{closure:(.*):\d+\}/',
            static fn (array $matches): string => '{closure:'.(str_contains($matches[1], '/') ? self::relativeFile($matches[1], $basePath) : $matches[1]).'}',
            $function,
        ) ?? $function;
    }

    /** @internal */
    private static function relativeFile(string $file, string $basePath): string
    {
        $file = preg_replace("/\\(\\d+\\) : eval\\(\\)'d code$/", '', $file) ?? $file;
        $prefix = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR;

        return str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : basename($file);
    }

    /** @internal */
    private static function isInsideProject(string $file, string $basePath): bool
    {
        return str_starts_with($file, rtrim($basePath, '/\\').DIRECTORY_SEPARATOR);
    }

    /**
     * The host and port of a URL become `[host]`, so internal host names
     * never leave the project; the scheme and the path stay for debugging.
     *
     * @internal
     */
    private static function withoutHost(string $authorityAndPath): string
    {
        $slash = strpos($authorityAndPath, '/');
        $host = $slash === false ? $authorityAndPath : substr($authorityAndPath, 0, $slash);

        return $host === '' ? $authorityAndPath : '[host]'.substr($authorityAndPath, strlen($host));
    }

    /**
     * Webhook and signed URLs carry their secret as a path segment
     * (`/services/T000/B000/<secret>`, bot tokens with `-` and `_`). A long
     * segment of letters, digits, `-` and `_` is masked, even when it is a
     * readable slug: a lost route word costs less than a leaked secret.
     *
     * @internal
     */
    private static function withoutPathSecrets(string $path): string
    {
        return preg_replace('#(?<=/)[A-Za-z0-9_-]{16,}(?=[/?\#]|$)#', self::MASKED, $path) ?? self::MASKED;
    }

    /**
     * The project root is removed; any other absolute path becomes its file
     * name. A single POSIX segment like `/login` is ambiguous without a
     * known project root or file scheme. Web URL paths and PHP namespaces
     * are left alone.
     *
     * @internal
     */
    private static function relativePaths(string $message, string $basePath): string
    {
        $base = rtrim($basePath, '/\\');
        $withoutBasePath = $base === '' ? $message : (preg_replace(
            '#'.preg_quote($base, '#').'(?:[\\\\/]|(?=[\s\'")\],;]|\z))#',
            '',
            $message,
        ) ?? self::MASKED);

        return preg_replace(
            [
                '#(?<![\w.:\]/-])/+(?:[^\s\'"/]+/)+([^\s\'"/]+)#',
                '#(?<![\w\\\\])[a-z]:[\\\\/](?:[^\s\'"\\\\/]+[\\\\/])*([^\s\'"\\\\/]+)#i',
                '#(?<![\w\\\\])\\\\\\\\[^\s\'"\\\\/]+(?:\\\\[^\s\'"\\\\/]+)*\\\\([^\s\'"\\\\/]+)#',
            ],
            '$1',
            $withoutBasePath,
        ) ?? $withoutBasePath;
    }
}
