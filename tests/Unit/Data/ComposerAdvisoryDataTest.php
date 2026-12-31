<?php

declare(strict_types=1);

use Qiick\Excubia\Data\ComposerAdvisoryData;

it('returns a dense list of distinct first fixed versions in range order', function () {
    $advisory = new ComposerAdvisoryData(
        'ADVISORY-1',
        'example/package',
        '>=1.0,<v1.3.2|>=1.1,<1.3.2|<=2.0.0|>=3.0,<3.1.0-rc.2',
        null,
        null,
    );

    expect($advisory->fixedVersions())->toBe(['1.3.2', '3.1.0-rc.2']);
});
