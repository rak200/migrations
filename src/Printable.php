<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Utils\Regex;
use Rak200\Utils\Str;

use function ord;
use function preg_match;
use function sprintf;

/**
 * Text for a terminal, with nothing in it that the terminal would obey.
 *
 * What the history holds is written by whoever writes to its table, and a person decides by what is
 * shown of it. A control character can erase a line, or write over it, and some characters of Unicode
 * reverse the order of the text.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Printable
{
    /** Control characters but for the tab and the end of a line, and the ones that change the direction of a text. */
    private const string UNSAFE = '/(?!\r\n)[^\P{Cc}\t\n]|[\x{61C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** The text, with the code of each such character in its place, such as `\u{1B}`. */
    public static function text(string $text): string
    {
        // Bytes that are not UTF-8 can be control characters too, to a terminal in another encoding.
        return preg_match('//u', $text) === 1
            ? Regex::replaceCallback(self::UNSAFE, static fn (array $match): string => sprintf('\u{%X}', Str::ord($match[0])), $text)
            : Regex::replaceCallback('/(?!\r\n)[^\t\n\x20-\x7E]/', static fn (array $match): string => sprintf('\x%02X', ord($match[0])), $text);
    }

    /** The same for what is one line, with the code of a tab and of the end of a line too. */
    public static function line(string $text): string
    {
        return Regex::replaceCallback('/[\t\r\n]/', static fn (array $match): string => sprintf('\u{%X}', ord($match[0])), self::text($text));
    }

    /** Which migration it is, on one line, such as `blog/20261216143000_create_plans`. */
    public static function name(Attempt|MigrationFile $migration): string
    {
        return self::id($migration) . self::line("_{$migration->name}");
    }

    /** The same as `resolve` takes it, such as `blog/20261216143000`. */
    public static function id(Attempt|MigrationFile $migration): string
    {
        return self::line(($migration->module === null ? '' : "{$migration->module}/") . $migration->version);
    }
}
