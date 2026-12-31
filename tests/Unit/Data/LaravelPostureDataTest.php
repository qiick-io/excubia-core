<?php

declare(strict_types=1);

use Qiick\Excubia\Data\LaravelPostureData;

it('uses the documented defaults when production posture was not supplied', function () {
    $posture = new LaravelPostureData('production', false, true, true, true, false, [], 0, null, true, null, new DateTimeImmutable('2026-10-31T12:00:00Z'));

    expect($posture->hasApplicationKey)->toBeTrue()
        ->and($posture->isApplicationUrlHttps)->toBeFalse()
        ->and($posture->isSessionCookieSecure)->toBeTrue()
        ->and($posture->isSessionCookieHttpOnly)->toBeTrue()
        ->and($posture->hasCorsWildcardOrigin)->toBeFalse()
        ->and($posture->isCorsCredentialSupportEnabled)->toBeFalse()
        ->and($posture->isDefaultLogLevelDebug)->toBeFalse()
        ->and($posture->phpRuntimeSource())->toBe('Checked on the web SAPI (health endpoint snapshot, 0 minutes old).');
});
