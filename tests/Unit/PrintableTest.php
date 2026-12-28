<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Printable;

/**
 * @internal
 */
#[CoversClass(Printable::class)]
final class PrintableTest extends TestCase
{
    #[DataProvider('texts')]
    public function testItWritesTheCodeOfWhatATerminalWouldObey(string $text, string $printed): void
    {
        $this->assertSame($printed, Printable::text($text));
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        $kept = "SELECT 'é 💾 日本 \\ \" \u{A0}'\n\tFROM t\r\nWHERE a = 1";

        yield 'what a person writes' => [$kept, $kept];

        yield 'one that erases the line' => ["up\x1B[2K\x1B[1Gdown", 'up\u{1B}[2K\u{1B}[1Gdown'];

        yield 'the same in one character' => ["up\u{9B}2K", 'up\u{9B}2K'];

        yield 'the start of the line, a step back, and the last of them' => ["a\rb\x08c\x7Fd\x00", 'a\u{D}b\u{8}c\u{7F}d\u{0}'];

        yield 'the start of the line, twice' => ["a\r\r\nb", "a\\u{D}\r\nb"];

        yield 'text in the other direction' => ["a\u{202E}b\u{202A}c\u{2066}d\u{2069}e\u{200E}f\u{200F}g\u{61C}h", 'a\u{202E}b\u{202A}c\u{2066}d\u{2069}e\u{200E}f\u{200F}g\u{61C}h'];

        yield 'bytes that are not UTF-8' => ["caf\xE9\x1B[2K\x9B\r\n\t~ \r", "caf\\xE9\\x1B[2K\\x9B\r\n\t~ \\x0D"];
    }

    public function testALineHasNoOtherLineInIt(): void
    {
        $this->assertSame('caf\xE9\u{D}\u{A}\u{9}b', Printable::line("caf\xE9\r\n\tb"));
        $this->assertSame('é \u{1B}[2K\u{A}\u{A}b', Printable::line("é \x1B[2K\n\nb"));
    }
}
