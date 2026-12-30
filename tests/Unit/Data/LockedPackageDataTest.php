<?php

declare(strict_types=1);

use Qiick\Excubia\Data\LockedPackageData;

it('continues past invalid licenses and trims valid ids before deduplicating', function () {
    expect(LockedPackageData::licensesFrom([
        ['unrecognized' => 'GPL-3.0'],
        ' MIT ',
        123,
        ['type' => 'Apache-2.0'],
        'MIT',
    ]))->toBe(['MIT', 'Apache-2.0']);
});
