<?php

declare(strict_types=1);

use Qiick\Excubia\Data\EnvExampleSyncConfigurationData;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;

it('accepts ignored keys from Laravel config and preserves the custom glob rules', function () {
    $configuration = new EnvExampleSyncConfigurationData(['Custom_?', 'WORKER_2']);
    $configKeys = [
        'ABLY_KEY', 'APP_PREVIOUS_KEYS', 'ARGON_THREADS', 'ASSET_URL', 'AUTH_GUARD', 'AWS_BUCKET',
        'BCRYPT_LIMIT', 'BCRYPT_ROUNDS', 'BEANSTALKD_QUEUE', 'BROADCAST_CONNECTION',
        'CACHE_STORAGE_PATH', 'CONCURRENCY_DRIVER', 'DB_CACHE_CONNECTION', 'DB_CHARSET',
        'DB_COLLATION', 'DB_DIRECT_HOST', 'DB_FOREIGN_KEYS', 'DB_MASK_BINDINGS', 'DB_POOLED',
        'DB_QUEUE', 'DB_SOCKET', 'DB_SSLMODE', 'DB_URL', 'DYNAMODB_ENDPOINT', 'FRONTEND_URL',
        'HASH_DRIVER', 'HASH_VERIFY', 'IMAGE_DRIVER', 'LOG_DAILY_DAYS', 'LOG_DEPRECATIONS_TRACE',
        'LOG_PAPERTRAIL_URL', 'LOG_SLACK_USERNAME', 'LOG_STDERR_FORMATTER', 'LOG_SYSLOG_FACILITY',
        'MAIL_EHLO_DOMAIN', 'MAIL_LOG_CHANNEL', 'MAIL_MARKDOWN_THEME', 'MAIL_SENDMAIL_PATH',
        'MAIL_URL', 'MEMCACHED_HOST', 'MERCURE_URL', 'MYSQL_ATTR_SSL_CA', 'PAPERTRAIL_URL',
        'PHP_CLI_SERVER_WORKERS', 'POSTMARK_TOKEN', 'PUSHER_APP_ID', 'QUEUE_FAILED_DRIVER',
        'REDIS_BACKOFF_BASE', 'REDIS_CACHE_DB', 'REDIS_CLIENT', 'REDIS_CLUSTER',
        'REDIS_COMMAND_RETRIES', 'REDIS_DB', 'REDIS_MAX_RETRIES', 'REDIS_PERSISTENT',
        'REDIS_PREFIX', 'REDIS_QUEUE', 'REDIS_URL', 'REDIS_USERNAME', 'RESEND_KEY', 'REVERB_HOST',
        'SESSION_CACHE_KEY', 'SESSION_CONNECTION', 'SESSION_COOKIE', 'SESSION_EXPIRE_ON_CLOSE',
        'SESSION_HTTP_ONLY', 'SESSION_PARTITIONED_COOKIE', 'SESSION_SAME_SITE', 'SESSION_SECURE_COOKIE',
        'SESSION_STORE', 'SESSION_TABLE', 'SLACK_BOT_USER_TOKEN', 'SQS_QUEUE', 'VIEW_COMPILED_PATH',
        'VITE_APP_NAME', 'custom_X', 'WORKER_2',
    ];

    foreach ($configKeys as $configKey) {
        expect($configuration->isIgnored($configKey))->toBeTrue($configKey);
    }

    expect($configuration->isIgnored('Custom_'))->toBeFalse()
        ->and($configuration->isIgnored('Custom_12'))->toBeFalse()
        ->and($configuration->isIgnored('PREFIX_CUSTOM_X'))->toBeFalse()
        ->and((new EnvExampleSyncConfigurationData(['Custom_?'], false))->isIgnored('AWS_BUCKET'))->toBeFalse();
});

it('reports the index of a malformed ignore pattern', function (string $pattern) {
    expect(fn () => new EnvExampleSyncConfigurationData(['FIRST', $pattern]))
        ->toThrow(InvalidConfigurationException::class, 'checks.env-example-sync.ignoreKeys[1] must be an environment key name or glob: letters, digits, _ and the wildcards * and ?.');
})->with([
    'empty' => [''],
    'whitespace' => [' KEY'],
    'punctuation' => ['KEY.NAME'],
    'expression' => ['[A-Z]'],
]);
