<?php

declare(strict_types=1);

namespace Qiick\Excubia\Services;

/**
 * Keep project text on one line and escape it for the renderer that owns the layout.
 *
 * @internal
 */
final class ReportTextService
{
    /**
     * Remove characters that can change the line layout or display order.
     *
     * @internal
     */
    public static function plain(string $text): string
    {
        $text = preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text) ?? '';

        return trim(preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $text) ?? '');
    }

    /**
     * Render literal text inside a Markdown list item.
     *
     * @internal
     */
    public static function markdown(string $text): string
    {
        $text = strtr(self::plain($text), [
            '\\' => '\\\\',
            '*' => '\*',
            '_' => '\_',
            '`' => '\`',
            '~' => '\~',
            '[' => '\[',
            ']' => '\]',
            '|' => '\|',
            '#' => '\#',
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            ':' => '&#58;',
            '@' => '&#64;',
        ]);

        // GFM can turn www. into a link and leading markers into nested lists.
        return preg_replace_callback(
            '/\bwww\K\.|^(?:[+-]|\d{1,9}\K[.)])/i',
            static fn (array $matches): string => '&#'.ord($matches[0]).';',
            $text,
        ) ?? '';
    }

    /**
     * Treat the input as literal SARIF message text, including link and argument delimiters.
     *
     * @internal
     */
    public static function sarifMessage(string $text): string
    {
        return strtr(self::plain($text), [
            '\\' => '\\\\',
            '[' => '\[',
            ']' => '\]',
            '{' => '{{',
            '}' => '}}',
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
        ]);
    }
}
