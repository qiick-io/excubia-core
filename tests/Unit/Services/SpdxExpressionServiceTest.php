<?php

declare(strict_types=1);

use Qiick\Excubia\Data\DependencyLicensesConfigurationData;
use Qiick\Excubia\Enums\LicenseVerdictEnum;
use Qiick\Excubia\Services\SpdxExpressionService;

function licenseVerdict(array $declaredLicenses, array $allowed = [], array $denied = []): LicenseVerdictEnum
{
    return (new SpdxExpressionService)->verdict($declaredLicenses, new DependencyLicensesConfigurationData($allowed, $denied));
}

it('classifies single ids', function (string $licenseId, LicenseVerdictEnum $verdict) {
    expect(licenseVerdict([$licenseId]))->toBe($verdict);
})->with([
    'permissive' => ['MIT', LicenseVerdictEnum::Permitted],
    'case-insensitive known id' => ['apache-2.0', LicenseVerdictEnum::Permitted],
    'weak copyleft' => ['LGPL-2.1-only', LicenseVerdictEnum::Permitted],
    'gpl' => ['GPL-3.0-only', LicenseVerdictEnum::StrongCopyleft],
    'agpl' => ['AGPL-3.0', LicenseVerdictEnum::StrongCopyleft],
    'sspl' => ['SSPL-1.0', LicenseVerdictEnum::StrongCopyleft],
    'eupl' => ['EUPL-1.2', LicenseVerdictEnum::StrongCopyleft],
    'plus suffix' => ['GPL-2.0+', LicenseVerdictEnum::StrongCopyleft],
    'or-later suffix' => ['LGPL-3.0-or-later', LicenseVerdictEnum::Permitted],
    'unknown id' => ['Acme-Custom-1.0', LicenseVerdictEnum::Unknown],
    'npm private marker' => ['UNLICENSED', LicenseVerdictEnum::Unknown],
    'composer proprietary' => ['proprietary', LicenseVerdictEnum::Unknown],
]);

it('treats a missing license and an unparseable expression as unknown', function (array $declaredLicenses) {
    expect(licenseVerdict($declaredLicenses))->toBe(LicenseVerdictEnum::Unknown);
})->with([
    'none declared' => [[]],
    'free text' => [['SEE LICENSE IN LICENSE.md']],
    'dangling operator' => [['MIT OR']],
    'unbalanced parenthesis' => [['(MIT OR Apache-2.0']],
    'operator first' => [['AND MIT']],
    'empty parentheses' => [['()']],
    'stray closing parenthesis' => [['MIT)']],
    'with without exception' => [['GPL-2.0-only WITH']],
]);

it('keeps the mildest option of OR and the worst part of AND', function (string $expression, LicenseVerdictEnum $verdict) {
    expect(licenseVerdict([$expression]))->toBe($verdict);
})->with([
    'or with a permissive option' => ['MIT OR GPL-3.0-only', LicenseVerdictEnum::Permitted],
    'or of two copylefts' => ['GPL-2.0-only OR AGPL-3.0-only', LicenseVerdictEnum::StrongCopyleft],
    'lower-case or in parentheses' => ['(GPL-3.0-only or MIT)', LicenseVerdictEnum::Permitted],
    'and with a copyleft part' => ['MIT AND GPL-3.0-only', LicenseVerdictEnum::StrongCopyleft],
    'and of permissive parts' => ['MIT AND BSD-3-Clause', LicenseVerdictEnum::Permitted],
    'and binds tighter than or' => ['MIT OR GPL-3.0-only AND Apache-2.0', LicenseVerdictEnum::Permitted],
    'parentheses group the or' => ['(MIT OR GPL-3.0-only) AND AGPL-3.0-only', LicenseVerdictEnum::StrongCopyleft],
    'nested parentheses' => ['((MIT))', LicenseVerdictEnum::Permitted],
    'with exception keeps the license' => ['GPL-2.0-only WITH Classpath-exception-2.0', LicenseVerdictEnum::StrongCopyleft],
    'unknown option loses to permissive' => ['Acme-1.0 OR ISC', LicenseVerdictEnum::Permitted],
    'unknown beats copyleft in or' => ['Acme-1.0 OR GPL-3.0-only', LicenseVerdictEnum::Unknown],
]);

it('reads several Composer entries as a choice', function () {
    expect(licenseVerdict(['GPL-3.0-only', 'MIT']))->toBe(LicenseVerdictEnum::Permitted)
        ->and(licenseVerdict(['GPL-3.0-only', 'SEE LICENSE IN x']))->toBe(LicenseVerdictEnum::Unknown);
});

it('applies denied before allowed and both before the built-in lists', function () {
    expect(licenseVerdict(['GPL-3.0-only'], allowed: ['GPL-*']))->toBe(LicenseVerdictEnum::Permitted)
        ->and(licenseVerdict(['MIT'], denied: ['mit']))->toBe(LicenseVerdictEnum::Denied)
        ->and(licenseVerdict(['GPL-3.0-only'], allowed: ['GPL-*'], denied: ['GPL-3.0']))->toBe(LicenseVerdictEnum::Denied)
        ->and(licenseVerdict(['Acme-Custom-1.0'], allowed: ['Acme-Custom-?.?']))->toBe(LicenseVerdictEnum::Permitted)
        ->and(licenseVerdict(['MIT OR SSPL-1.0'], denied: ['SSPL-*']))->toBe(LicenseVerdictEnum::Permitted)
        ->and(licenseVerdict(['MIT AND SSPL-1.0'], denied: ['SSPL-*']))->toBe(LicenseVerdictEnum::Denied);
});

it('matches the suffix spellings of an id', function () {
    expect(licenseVerdict(['GPL-2.0+'], allowed: ['GPL-2.0-or-later']))->toBe(LicenseVerdictEnum::Permitted)
        ->and(licenseVerdict(['GPL-2.0-or-later'], allowed: ['GPL-2.0']))->toBe(LicenseVerdictEnum::Permitted)
        ->and(licenseVerdict(['GPL-2.0-only'], allowed: ['GPL-2.0']))->toBe(LicenseVerdictEnum::Permitted)
        ->and(licenseVerdict(['GPL-3.0-only'], allowed: ['GPL-2.0']))->toBe(LicenseVerdictEnum::StrongCopyleft);
});

it('lists the ids an expression names', function () {
    $service = new SpdxExpressionService;

    expect($service->licenseIds('MIT'))->toBe(['MIT'])
        ->and($service->licenseIds('(MIT OR Apache-2.0) AND MIT'))->toBe(['MIT', 'Apache-2.0'])
        ->and($service->licenseIds('GPL-2.0-only WITH Classpath-exception-2.0'))->toBe(['GPL-2.0-only'])
        ->and($service->licenseIds('SEE LICENSE IN LICENSE.md'))->toBe(['SEE LICENSE IN LICENSE.md']);
});

it('knows every built-in permissive and weak copyleft id', function (string $licenseId) {
    expect(licenseVerdict([$licenseId]))->toBe(LicenseVerdictEnum::Permitted);
})->with([
    '0BSD', 'AFL-2.1', 'AFL-3.0', 'Apache-1.1', 'Apache-2.0', 'Artistic-2.0', 'BlueOak-1.0.0',
    'BSD-2-Clause', 'BSD-3-Clause', 'BSD-3-Clause-Clear', 'BSD-4-Clause', 'BSL-1.0', 'CC-BY-3.0',
    'CC-BY-4.0', 'CC0-1.0', 'CDDL-1.0', 'CDDL-1.1', 'EPL-1.0', 'EPL-2.0', 'ISC', 'LGPL-2.0',
    'LGPL-2.1', 'LGPL-3.0', 'MIT', 'MIT-0', 'MPL-1.1', 'MPL-2.0', 'MS-PL', 'NCSA', 'OFL-1.1',
    'PHP-3.0', 'PHP-3.01', 'PostgreSQL', 'Python-2.0', 'Ruby', 'Unicode-3.0', 'Unicode-DFS-2016',
    'Unlicense', 'WTFPL', 'X11', 'Zlib',
]);

it('treats every strong copyleft family as strong copyleft in any case', function (string $licenseId) {
    expect(licenseVerdict([$licenseId]))->toBe(LicenseVerdictEnum::StrongCopyleft);
})->with(['gpl-3.0-only', 'AGPL-3.0-or-later', 'SSPL-1.0', 'EUPL-1.2', 'OSL-3.0', 'RPL-1.5', 'Sleepycat']);

it('matches a policy entry against the id exactly as declared', function () {
    expect(licenseVerdict(['GPL-3.0+'], denied: ['GPL-3.0+']))->toBe(LicenseVerdictEnum::Denied);
});

it('keeps the strictest part of AND wherever it stands', function () {
    expect(licenseVerdict(['GPL-3.0-only AND MIT']))->toBe(LicenseVerdictEnum::StrongCopyleft);
});

it('rejects expressions with a stray token, operator or exception', function (string $expression) {
    expect((new SpdxExpressionService)->licenseIds($expression))->toBe([$expression]);
})->with([
    'unclosed group' => ['(MIT X'],
    'not an id' => ['MIT OR %%%'],
    'bad exception' => ['MIT WITH %%%'],
    'AND as an id' => ['MIT OR AND'],
    'OR as an id' => ['MIT AND OR'],
    'WITH as an id' => ['MIT OR WITH'],
    'lower-case operator as an id' => ['MIT OR and'],
]);
