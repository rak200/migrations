<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\NonTransactionalMigration;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\PlannedStep;
use Rak200\Migrations\Reversal;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_map;

/**
 * @internal
 */
#[CoversClass(PlannedMigration::class)]
final class PlannedMigrationTest extends TestCase
{
    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    #[DataProvider('bodies')]
    public function testItRendersEveryStepInOrder(string $body): void
    {
        $file = $this->folder->migration($body);
        $target = self::target();
        $migration = new PlannedMigration($file, $target);

        $this->assertSame($file, $migration->file);
        $this->assertSame($target, $migration->target);
        $this->assertSame(
            ['SELECT 1', 'SELECT 2', 'SELECT 3'],
            array_map(static fn (PlannedStep $step): string => $step->statements[0]->sql, $migration->steps)
        );
    }

    /** @return iterable<string, array{string}> */
    public static function bodies(): iterable
    {
        yield 'a list' => ["return [new RawSql('SELECT 1'), new RawSql('SELECT 2'), new RawSql('SELECT 3')];"];

        yield 'a generator that takes in another, whose keys repeat' => [
            "yield new RawSql('SELECT 1'); yield from [new RawSql('SELECT 2'), new RawSql('SELECT 3')];",
        ];
    }

    public function testTheMigrationIsToldTheDialect(): void
    {
        $migration = new PlannedMigration($this->folder->migration('yield new RawSql("SELECT {$dialect->version}");'), self::target());

        $this->assertSame('SELECT 12.3', $migration->steps[0]->statements[0]->sql);
    }

    public function testAMigrationCanHaveNoStep(): void
    {
        $this->assertSame([], new PlannedMigration($this->folder->migration('return [];'), self::target())->steps);
    }

    #[DataProvider('transactions')]
    public function testItSaysWhetherItRunsInATransaction(bool $mariaDb, string $body): void
    {
        $file = $this->folder->migration($body);

        $this->assertSame($mariaDb, new PlannedMigration($file, self::target())->inTransaction);
        $this->assertTrue(new PlannedMigration($file, new Target(new PostgresDialect('18')))->inTransaction);
    }

    /** @return iterable<string, array{bool, string}> whether it does on MariaDB, as PostgreSQL has all of them in one */
    public static function transactions(): iterable
    {
        $rows = "Rak200\\SqlBuilder\\Dml\\Update::create()->table('users')->set('a', 1)->where(Rak200\\SqlBuilder\\Common\\Expr::isNull('a'))";

        yield 'no step' => [true, 'return [];'];

        yield 'builders of rows' => [true, "yield {$rows}; yield {$rows};"];

        yield 'raw SQL with nothing for MariaDB' => [true, "yield {$rows}; yield new RawSql(mariadb: [], pgsql: 'SELECT 1');"];

        yield 'raw SQL' => [false, "yield {$rows}; yield new RawSql('SELECT 1', 'SELECT 1');"];

        yield 'a builder of a table' => [false, "yield Table::alter('users')->dropIndex('a'); yield {$rows};"];
    }

    public function testOneThatAsksForItRunsOutsideATransactionOnBoth(): void
    {
        $file = $this->folder->migration("yield Update::create()->table('users')->set('a', 1);", interface: NonTransactionalMigration::class);

        $this->assertFalse(new PlannedMigration($file, self::target())->inTransaction);
        $this->assertFalse(new PlannedMigration($file, new Target(new PostgresDialect('18')))->inTransaction);
    }

    public function testOnMariaDbATableWithNoTransactionsKeepsItOutsideOne(): void
    {
        $file = $this->folder->migration("yield Update::create()->table('users')->set('a', 1); yield Update::create()->table('Logs')->set('a', 1);");

        $this->assertTrue(new PlannedMigration($file, self::target(), ['log', 'tables'])->inTransaction);
        $this->assertFalse(new PlannedMigration($file, self::target(), ['log', 'logs'])->inTransaction);
        // PostgreSQL has none, and there it would change nothing.
        $this->assertTrue(new PlannedMigration($file, new Target(new PostgresDialect('18')), ['logs'])->inTransaction);
    }

    public function testItGivesEveryStatementOfItsSteps(): void
    {
        $migration = new PlannedMigration($this->folder->migration("yield new RawSql(['SELECT 1', 'SELECT 2']); yield new RawSql(mariadb: [], pgsql: 'SELECT 0'); yield new RawSql('SELECT 3');"), self::target());

        $this->assertSame(['SELECT 1', 'SELECT 2', 'SELECT 3'], array_map(static fn (PreparedStatement $statement): string => $statement->sql, $migration->statements()));
    }

    #[DataProvider('refusals')]
    public function testItNamesTheFileAndTheStepItCannotRender(string $body, int $step, string $message): void
    {
        $file = $this->folder->migration($body);

        try {
            new PlannedMigration($file, self::target());
            $this->fail('It was rendered.');
        } catch (InvalidMigrationException $error) {
            $refusal = $error->getPrevious()?->getMessage() ?? '';

            $this->assertStringContainsString($message, $refusal);
            $this->assertSame("{$file->path}, step {$step}: {$refusal}", $error->getMessage());
        }
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function refusals(): iterable
    {
        yield 'by the plan' => ["yield new RawSql('SELECT 1'); yield 'SELECT 2';", 2, 'A step is a builder'];

        yield 'by the builder' => ["yield new RawSql('SELECT 1'); yield new RawSql('SELECT 2'); yield Table::alter('users');", 3, 'No ALTER TABLE operations'];

        yield 'by PHP' => ['yield Table::nothing();', 1, 'Call to undefined method'];
    }

    public function testAFileThatReturnsNoMigrationIsNoStepsFault(): void
    {
        $path = $this->folder->write('20261216143000_a.php', '<?php return 1;');

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs("{$path} has to return a Rak200\\Migrations\\Migration, and returned int.");

        new PlannedMigration(new MigrationFile($path), self::target());
    }

    public function testItsBuildersSayWhatUndoesItTheLastStepFirst(): void
    {
        $body = "yield Table::create('a')->column(Column::create('id', DataType::Int)); yield new RawSql(mariadb: [], pgsql: []); yield Table::alter('b')->renameTo('c');";

        $reversal = new PlannedMigration($this->folder->migration($body), self::target())->reversal();

        $this->assertSame([['ALTER TABLE `c` RENAME TO `b`'], [], ['DROP TABLE `a`']], self::undoing($reversal));
        $this->assertSame([false, true, null], [$reversal->inTransaction, $reversal->erases, $reversal->reason]);
    }

    #[DataProvider('irreversible')]
    public function testItSaysWhyNothingUndoesIt(string $body, string $reason): void
    {
        $this->assertEquals(new Reversal(reason: $reason), new PlannedMigration($this->folder->migration($body), self::target())->reversal());
    }

    /** @return iterable<string, array{string, string}> */
    public static function irreversible(): iterable
    {
        yield 'the first step that does not say' => [
            "yield Table::alter('a')->renameTo('b'); yield new RawSql('SELECT 1'); yield Table::drop('c');",
            'It has no down(), and step 2 gives none: Raw SQL does not say what undoes it.',
        ];

        yield 'what undoes it, and the server cannot do' => [
            "yield Table::alter('a')->modifyColumn(Column::create('b', DataType::Int), Column::create('b', DataType::Enum));",
            'It has no down(), and step 1 gives none: b is ENUM and has no values; give it some with values().',
        ];
    }

    /** @param list<list<string>> $steps the SQL of each */
    #[DataProvider('byHand')]
    public function testADownWrittenByHandWins(string $down, array $steps, bool $inTransactionOnMariaDb, bool $erases): void
    {
        $file = $this->folder->migration("yield Table::alter('a')->renameTo('b'); yield new RawSql('SELECT 1', 'SELECT 1');", down: $down);

        $reversal = new PlannedMigration($file, self::target())->reversal();

        $this->assertSame($steps, self::undoing($reversal));
        $this->assertSame([$inTransactionOnMariaDb, $erases, null], [$reversal->inTransaction, $reversal->erases, $reversal->reason]);
        $this->assertTrue(new PlannedMigration($file, new Target(new PostgresDialect('18')))->reversal()->inTransaction);
    }

    /** @return iterable<string, array{string, list<list<string>>, bool, bool}> */
    public static function byHand(): iterable
    {
        yield 'in its own order' => ["yield new RawSql(['SELECT 1', 'SELECT 2'], []); yield new RawSql(\"SELECT '{\$dialect->version}'\", []);", [['SELECT 1', 'SELECT 2'], ["SELECT '12.3'"]], false, true];

        yield 'with rows alone' => ["yield Update::create()->table('a')->set('b', 1);", [['UPDATE `a` SET `b` = ?']], true, true];

        yield 'with what erases nothing' => ["yield Table::alter('a')->renameTo('b');", [['ALTER TABLE `a` RENAME TO `b`']], false, false];

        yield 'with nothing to undo' => ['return [];', [], true, false];
    }

    public function testOneThatAsksForItIsUndoneOutsideATransactionToo(): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1', 'SELECT 1');", interface: NonTransactionalMigration::class, down: 'return [];');

        $this->assertFalse(new PlannedMigration($file, self::target())->reversal()->inTransaction);
        $this->assertFalse(new PlannedMigration($file, new Target(new PostgresDialect('18')))->reversal()->inTransaction);
    }

    public function testWhetherTheServerIsStrictCountsForWhatErases(): void
    {
        $column = "Column::create('b', DataType::Int)";
        $file = $this->folder->migration("yield Table::alter('a')->modifyColumn({$column}, {$column}->nullable(false));");

        $this->assertFalse(new PlannedMigration($file, self::target())->reversal()->erases);
        $this->assertTrue(new PlannedMigration($file, self::target(), isStrict: false)->reversal()->erases);
    }

    /** What the plan checked is what is recorded, even when the file changed since. */
    public function testItGivesTheSameReversalEachTime(): void
    {
        $migration = new PlannedMigration($this->folder->migration('return [];', down: 'yield new RawSql("SELECT \'" . bin2hex(random_bytes(8)) . "\'");'), self::target());

        $this->assertSame($migration->reversal(), $migration->reversal());
    }

    public function testItsBuildersSayWhatUndoesOnlyItsFirstSteps(): void
    {
        $body = "yield Table::create('a')->column(Column::create('id', DataType::Int)); yield new RawSql(mariadb: [], pgsql: []); yield Table::alter('b')->renameTo('c'); yield new RawSql('SELECT 1');";
        $migration = new PlannedMigration($this->folder->migration($body), self::target());
        $whole = $migration->reversal();

        $undoing = static fn (int $steps): array => self::undoing($migration->reversalOf($steps));

        $this->assertSame([[], [['DROP TABLE `a`']], [[], ['DROP TABLE `a`']], [['ALTER TABLE `c` RENAME TO `b`'], [], ['DROP TABLE `a`']]], [$undoing(0), $undoing(1), $undoing(2), $undoing(3)]);
        $this->assertSame([false, true, null], [$migration->reversalOf(3)->inTransaction, $migration->reversalOf(3)->erases, $migration->reversalOf(3)->reason]);
        $this->assertSame('It has no down(), and step 4 gives none: Raw SQL does not say what undoes it.', $migration->reversalOf(4)->reason);
        $this->assertSame($whole, $migration->reversal(), 'That of all of it is another.');
    }

    /** Which part of it is for the steps that ran, nothing says. */
    public function testADownWrittenByHandIsOfNoPart(): void
    {
        $file = $this->folder->migration("yield Table::alter('a')->renameTo('b'); yield new RawSql('SELECT 1');", down: "yield Table::alter('b')->renameTo('a');");

        $this->assertEquals(new Reversal(reason: 'Its down() is for all of it.'), new PlannedMigration($file, self::target())->reversalOf(1));
    }

    public function testItNamesTheStepOfItsDownThatItCannotRender(): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1');", down: "yield new RawSql('SELECT 1'); yield 'SELECT 2';");
        $migration = new PlannedMigration($file, self::target());

        $this->expectExceptionObject(new InvalidMigrationException("{$file->path}, step 2 of down(): A step is a builder of a statement, or a RawSql, and this is string."));

        $migration->reversal();
    }

    /** @return list<list<string>> */
    private static function undoing(Reversal $reversal): array
    {
        return array_map(static fn (array $statements): array => array_map(static fn (PreparedStatement $statement): string => $statement->sql, $statements), $reversal->steps);
    }

    private static function target(): Target
    {
        return new Target(new MariaDbDialect('12.3'));
    }
}
