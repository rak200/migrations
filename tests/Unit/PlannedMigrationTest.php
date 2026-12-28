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

    public function testItSaysWhetherItsSqlHasAName(): void
    {
        $migration = new PlannedMigration($this->folder->migration("yield new RawSql('SELECT * FROM plans'); yield new RawSql('SELECT * FROM logs');"), self::target());

        $this->assertSame([true, true, false, false], [$migration->mentions(['logs']), $migration->mentions(['users', 'plans']), $migration->mentions(['users']), $migration->mentions([])]);
        // Two statements make no word together.
        $this->assertFalse($migration->mentions(['plansSELECT']));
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

    private static function target(): Target
    {
        return new Target(new MariaDbDialect('12.3'));
    }
}
