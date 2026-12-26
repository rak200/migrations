<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\PdoText;

use function ini_get;
use function ini_set;
use function str_repeat;

/**
 * That PDO reads the same is for the database group to prove, with PDO itself.
 *
 * @internal
 */
#[CoversClass(PdoText::class)]
final class PdoTextTest extends TestCase
{
    /**
     * @param list<int> $placeholders
     * @param list<int> $escapes
     */
    #[DataProvider('texts')]
    public function testItFindsWhatPdoDoes(Engine $engine, string $sql, array $placeholders, array $escapes = []): void
    {
        $text = new PdoText($sql, $engine);

        $this->assertSame($sql, $text->sql);
        $this->assertSame($placeholders, $text->placeholders);
        $this->assertSame($escapes, $text->escapes);
    }

    /** @return iterable<string, array{0: Engine, 1: string, 2: list<int>, 3?: list<int>}> */
    public static function texts(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield "{$engine->name}, none" => [$engine, 'SELECT 1', []];

            yield "{$engine->name}, a value and a name" => [$engine, '? = :who_1', [0, 4]];

            yield "{$engine->name}, a string and its quote" => [$engine, "'it''s ?' ? ':x'", [10]];

            yield "{$engine->name}, a quoted name" => [$engine, '"a""?" ?', [7]];

            yield "{$engine->name}, comments" => [$engine, "/* it's\n ? */ ? -- it's ?\n ?", [14, 27]];

            yield "{$engine->name}, two colons, and a label" => [$engine, 'a::b l:LOOP [1:2] :=', []];
        }

        yield 'MariaDB, a backslash' => [Engine::MariaDB, <<<'SQL'
            'it\'s ?' ? "\"?" '\\' ?
            SQL, [10, 23]];

        yield 'MariaDB, a backtick' => [Engine::MariaDB, "`it's ?``?` ?", [12]];

        yield 'MariaDB, a number sign' => [Engine::MariaDB, "# it's ?\n ?", [10]];

        yield 'MariaDB, two hyphens with no space are no comment' => [Engine::MariaDB, "1--?\n--\n?", [3, 8]];

        yield 'MariaDB, and it has no ?? operator' => [Engine::MariaDB, 'a ?? b', [2, 3]];

        yield 'PostgreSQL, a backslash is one only after an E' => [Engine::PostgreSQL, <<<'SQL'
            '\' ? E'it\'s ''\'?' ? e'\\' ?
            SQL, [4, 21, 29]];

        yield 'PostgreSQL, between dollars' => [Engine::PostgreSQL, "\$\$ it's\n ? \$\$ ? \$a1\$ \$\$ ? \$b\$ \$a1\$ ? \$é\$?\$é\$", [14, 35]];

        yield 'PostgreSQL, a parameter of a function' => [Engine::PostgreSQL, '$1 ? $2', [3]];

        yield 'PostgreSQL, two hyphens' => [Engine::PostgreSQL, "1--?\n?", [5]];

        yield 'PostgreSQL, its ? operators' => [Engine::PostgreSQL, "a ?? '??' ??| ? ??&", [14], [2, 10, 16]];
    }

    public function testItReadsLongText(): void
    {
        $body = str_repeat('it is $ * 1, ', 100_000);

        $this->assertSame([1_300_005], new PdoText("/*{$body}*/ ?", Engine::MariaDB)->placeholders);
        $this->assertSame([1_300_005], new PdoText('$$' . $body . '$$ ?', Engine::PostgreSQL)->placeholders);
    }

    public function testItSaysWhenATextIsTooLongToRead(): void
    {
        $limit = (string) ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->expectException(InvalidMigrationException::class);
            $this->expectExceptionMessageIs('The statement cannot be searched for placeholders: Backtrack limit exhausted. A higher pcre.backtrack_limit may do.');

            new PdoText("'" . str_repeat("\\'", 50_000) . "' ?", Engine::MariaDB);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    #[DataProvider('builders')]
    public function testItWritesABuildersQuestionMarksForPdo(Engine $engine, string $sql, string $written): void
    {
        $this->assertSame($written, PdoText::fromBuilder($sql, $engine)->sql);
    }

    /** @return iterable<string, array{Engine, string, string}> */
    public static function builders(): iterable
    {
        yield 'an operator' => [Engine::PostgreSQL, "a ? 'b?' AND a ?| \"c?\"", "a ?? 'b?' AND a ??| \"c?\""];

        yield 'one written for PDO already' => [Engine::PostgreSQL, 'a ?? b', 'a ?? b'];

        yield 'MariaDB has none' => [Engine::MariaDB, 'a ? b', 'a ? b'];
    }
}
