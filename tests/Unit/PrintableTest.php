<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Direction;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Printable;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\State;
use Rak200\Migrations\Target;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;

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

    public function testAMigrationIsNamedByItsModuleItsVersionAndItsName(): void
    {
        $this->assertSame('20260101000000_add_plans', Printable::name(new MigrationFile('/app/migrations/20260101000000_add_plans.php')));
        $this->assertSame('blog/20260101000000_add_plans', Printable::name(new MigrationFile('/app/blog/20260101000000_add_plans.php', 'blog')));
    }

    /** Its name comes from the history, where anyone can write one. */
    public function testAnAttemptIsNamedOnOneLine(): void
    {
        $recorded = new RecordedMigration(new Target(new MariaDbDialect('12.3')), '', '', '');
        $attempt = new Attempt(1, "blog\n", new Version('20260101000000'), "a\x1B[2K", Direction::Up, State::Done, 1, $recorded, null, 1, 1, null, new DateTimeImmutable(), null);

        $this->assertSame('blog\u{A}/20260101000000_a\u{1B}[2K', Printable::name($attempt));
        $this->assertSame('blog\u{A}/20260101000000', Printable::id($attempt));
    }

    public function testWithoutItsNameItIsWhatACommandTakes(): void
    {
        $this->assertSame('20260101000000', Printable::id(new MigrationFile('/app/migrations/20260101000000_add_plans.php')));
        $this->assertSame('blog/20260101000000', Printable::id(new MigrationFile('/app/blog/20260101000000_add_plans.php', 'blog')));
    }
}
