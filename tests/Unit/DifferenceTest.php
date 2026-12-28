<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Difference;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\MigrationFile;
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

    #[DataProvider('texts')]
    public function testItSaysWhatChangedAndWhy(Difference $difference, string $text): void
    {
        $this->assertSame($text, (string) $difference);
    }

    /** @return iterable<string, array{Difference, string}> */
    public static function texts(): iterable
    {
        yield 'edited' => [self::difference(true, 'abc', 'axyc'), <<<'TEXT'
            blog/20261216143000_a.php gives other SQL than what ran. It was edited since.

            Where they differ, this ran:

            SELECT 'b';

            Where they differ, it gives this now:

            SELECT 'x';
            SELECT 'y';
            TEXT];

        yield 'not edited, and one statement more' => [self::difference(false, 'a', 'ab'), <<<'TEXT'
            blog/20261216143000_a.php gives other SQL than what ran. It was not edited since: a new release of rak200/sql-builder, the policy file, or something else it uses, changed that.

            Where they differ, it gives this now:

            SELECT 'b';
            TEXT];

        yield 'edited, and not rendered' => [self::difference(true, 'a', '', new InvalidMigrationException('The reason.')), <<<'TEXT'
            blog/20261216143000_a.php ran, and cannot be rendered now. It was edited since.
            The reason.

            This ran:

            SELECT 'a';
            TEXT];

        yield 'not edited, and not rendered' => [self::difference(false, 'a', '', new InvalidMigrationException('The reason.')), <<<'TEXT'
            blog/20261216143000_a.php ran, and cannot be rendered now. It was not edited since: a new release of rak200/sql-builder, the policy file, or something else it uses, changed that.
            The reason.

            This ran:

            SELECT 'a';
            TEXT];
    }

    public function testATerminalObeysNothingInWhatRan(): void
    {
        $this->assertStringContainsString("SELECT '\\u{1B}';", (string) self::difference(true, "\x1B", 'a'));
    }

    private static function difference(bool $edited, string $ran, string $now, ?InvalidMigrationException $error = null): Difference
    {
        return new Difference(new MigrationFile('blog/20261216143000_a.php'), $edited, self::statements($ran), self::statements($now), $error);
    }

    /** @return list<PreparedStatement> */
    private static function statements(string $letters): array
    {
        return $letters === '' ? [] : array_map(
            static fn (string $letter): PreparedStatement => new PreparedStatement('SELECT ?', [$letter], offsets: [7]),
            str_split($letters)
        );
    }

    /** @param list<PreparedStatement> $statements */
    private static function letters(array $statements): string
    {
        return implode('', array_map(static fn (PreparedStatement $statement): string => (string) $statement->parameters[0], $statements));
    }
}
