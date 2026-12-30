<?php

declare(strict_types=1);

use Qiick\Excubia\Services\ReportTextService;

it('keeps readable Unicode text on one line and discards malformed text', function () {
    expect(ReportTextService::plain("  Café\u{202e} menu\u{2028}Lunch\u{2069}\t"))
        ->toBe('Café menu Lunch')
        ->and(ReportTextService::plain("Incomplete UTF-8: \xFF"))->toBe('');
});

it('escapes Markdown punctuation, autolinks, and list markers in report text', function (string $text, string $escaped) {
    expect(ReportTextService::markdown($text))->toBe($escaped);
})->with([
    'backslash' => ['\\', '\\\\'],
    'markup punctuation' => ['*_`~[]|#&<>:@', '\*\_\`\~\[\]\|\#&amp;&lt;&gt;&#58;&#64;'],
    'web address' => ['WWW.example.test', 'WWW&#46;example.test'],
    'numbered list' => ['3. Release', '3&#46; Release'],
    'nested bullet' => ['- Release', '&#45; Release'],
]);

it('drops Markdown text when escaping cannot complete', function () {
    $previousJit = ini_set('pcre.jit', '0');
    $previousLimit = ini_set('pcre.backtrack_limit', '1');

    try {
        expect(ReportTextService::markdown('3. Release'))->toBe('')
            ->and(preg_last_error())->toBe(PREG_BACKTRACK_LIMIT_ERROR);
    } finally {
        ini_set('pcre.backtrack_limit', (string) $previousLimit);
        ini_set('pcre.jit', (string) $previousJit);
    }
});

it('preserves ordinary spaces while collapsing each run of line controls', function () {
    expect(ReportTextService::plain("First\r\n\tsecond  third\u{2029}fourth"))
        ->toBe('First second  third fourth');
});

it('escapes literal SARIF argument and link punctuation', function () {
    expect(ReportTextService::sarifMessage(' \{0} [docs] & <sample> '))
        ->toBe('\\\\{{0}} \[docs\] &amp; &lt;sample&gt;');
});
