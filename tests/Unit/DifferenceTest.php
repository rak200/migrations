<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Difference;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\RecordedSql;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_map;
use function str_split;

/**
 * @internal
 */
#[CoversClass(Difference::class)]
final class DifferenceTest extends TestCase
{
    /** Each letter is a statement. */
    #[DataProvider('changes')]
    public function testItKeepsOnlyWhatDiffers(string $ran, string $now, string $onlyRan, string $onlyNow): void
    {
        $difference = self::difference(true, $ran, $now);

        $this->assertSame($onlyRan, self::letters($difference->ran));
        $this->assertSame($onlyNow, self::letters($difference->now));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function changes(): iterable
    {
        yield 'one of them' => ['abc', 'axc', 'b', 'x'];

        yield 'all of them' => ['ab', 'xyz', 'ab', 'xyz'];

        yield 'one more at the start' => ['ab', 'xab', '', 'x'];

        yield 'one more at the end' => ['ab', 'abx', '', 'x'];

        yield 'one less in the middle' => ['abc', 'ac', 'b', ''];

        yield 'one less of two that are the same' => ['aa', 'a', 'a', ''];

        yield 'two, and what is between them' => ['abcde', 'axcye', 'bcd', 'xcy'];

        yield 'none left' => ['ab', '', 'ab', ''];
    }

    #[DataProvider('causes')]
    public function testItSaysWhetherAReleaseCanBeWhyAndWhetherItCanBeAccepted(Difference $difference, bool $upgraded, bool $acceptable): void
    {
        $this->assertSame([$upgraded, $acceptable], [$difference->upgraded, $difference->isAcceptable()]);
    }

    /** @return iterable<string, array{Difference, bool, bool}> */
    public static function causes(): iterable
    {
        $error = new InvalidMigrationException('The reason.');

        yield 'another release wrote it' => [self::difference(false, 'a', 'b', release: '0.20.0'), true, true];

        yield 'nothing says which one did' => [self::difference(false, 'a', 'b', release: null), true, true];

        yield 'this one did' => [self::difference(false, 'a', 'b'), false, true];

        yield 'edited too' => [self::difference(true, 'a', 'b', release: '0.20.0'), true, false];

        yield 'not rendered' => [self::difference(false, 'a', null, $error, '0.20.0'), true, false];
    }

    #[DataProvider('texts')]
    public function testItSaysWhatChangedAndWhy(Difference $difference, string $text): void
    {
        $this->assertSame($text, (string) $difference);
    }

    /** @return iterable<string, array{Difference, string}> */
    public static function texts(): iterable
    {
        $release = RecordedSql::release();

        yield 'edited' => [self::difference(true, 'abc', 'axyc'), <<<'TEXT'
            blog/20261216143000_a.php gives other SQL than what ran. It was edited since.

            Where they differ, this ran:

            SELECT 'b';

            Where they differ, it gives this now:

            SELECT 'x';
            SELECT 'y';
            TEXT];

        yield 'edited, and with another release' => [self::difference(true, 'a', 'b', release: '0.20.0'), <<<TEXT
            blog/20261216143000_a.php gives other SQL than what ran. It was edited since, and rak200/sql-builder went from 0.20.0 to {$release}.

            Where they differ, this ran:

            SELECT 'a';

            Where they differ, it gives this now:

            SELECT 'b';
            TEXT];

        yield 'not edited, with another release, and one statement less' => [self::difference(false, 'ab', 'a', release: '0.20.0'), <<<TEXT
            blog/20261216143000_a.php gives other SQL than what ran. It was not edited since, and rak200/sql-builder went from 0.20.0 to {$release}.

            Where they differ, this ran:

            SELECT 'b';
            TEXT];

        yield 'not edited, and one statement more' => [self::difference(false, 'a', 'ab'), <<<TEXT
            blog/20261216143000_a.php gives other SQL than what ran. It was not edited since, and rak200/sql-builder is still {$release}: the policy file, or something else that it uses, changed that.

            Where they differ, it gives this now:

            SELECT 'b';
            TEXT];

        yield 'edited, and not rendered' => [self::difference(true, 'a', null, new InvalidMigrationException('The reason.')), <<<'TEXT'
            blog/20261216143000_a.php ran, and cannot be rendered now. It was edited since.
            The reason.

            This ran:

            SELECT 'a';
            TEXT];

        yield 'not edited, and not rendered with another release' => [self::difference(false, 'a', null, new InvalidMigrationException('The reason.'), null), <<<TEXT
            blog/20261216143000_a.php ran, and cannot be rendered now. It was not edited since, and rak200/sql-builder went from an unknown release to {$release}.
            The reason.

            This ran:

            SELECT 'a';
            TEXT];
    }

    public function testATerminalObeysNothingInWhatRan(): void
    {
        $text = (string) self::difference(true, "\x1B", 'a', release: "0.20\n");

        $this->assertStringContainsString("SELECT '\\u{1B}';", $text);
        $this->assertStringContainsString(' went from 0.20\u{A} to ', $text);
    }

    /**
     * @param null|string $now     what the file gives now, or null when it cannot be rendered
     * @param null|string $release the one that wrote what ran. With an empty one, it is the one that is installed
     */
    private static function difference(bool $edited, string $ran, ?string $now, ?InvalidMigrationException $error = null, ?string $release = ''): Difference
    {
        $installed = RecordedSql::release();

        return new Difference(new MigrationFile('blog/20261216143000_a.php'), $edited, self::recorded($ran, $release === '' ? $installed : $release), $now === null ? null : self::recorded($now, $installed), $error);
    }

    private static function recorded(string $letters, ?string $release): RecordedMigration
    {
        $steps = [array_map(
            static fn (string $letter): PreparedStatement => new PreparedStatement('SELECT ?', [$letter]),
            $letters === '' ? [] : str_split($letters)
        )];

        return new RecordedMigration(new Target(new MariaDbDialect('12.3')), RecordedSql::checksum($steps), 'the file', RecordedSql::encode($steps), release: $release);
    }

    /** @param list<PreparedStatement> $statements */
    private static function letters(array $statements): string
    {
        return implode('', array_map(static fn (PreparedStatement $statement): string => (string) $statement->parameters[0], $statements));
    }
}
