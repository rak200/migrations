<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Plan;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

use function array_map;

/**
 * @internal
 */
#[CoversClass(Plan::class)]
final class PlanTest extends TestCase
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

    public function testItHoldsEveryMigrationInTheOrderGiven(): void
    {
        $first = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1');", '20270101000000_b.php');
        $second = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 2');", '20260101000000_a.php');
        $target = new Target(new PostgresDialect('18'));

        $plan = new Plan($target, [$first, $second]);

        $this->assertSame($target, $plan->target);
        $this->assertSame([$first, $second], array_map(static fn (PlannedMigration $migration): object => $migration->file, $plan->migrations));
        $this->assertSame('SELECT 2', $plan->migrations[1]->steps[0]->statements[0]->sql);
    }

    public function testOneStepRefusedStopsTheWholePlan(): void
    {
        $good = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1');", '20260101000000_a.php');
        $bad = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1'); yield new RawSql(mariadb: 'SELECT 2');", '20270101000000_b.php');

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("{$bad->path}, step 2: The raw SQL has nothing for PostgreSQL.");

        new Plan(new Target(new PostgresDialect('18')), [$good, $bad]);
    }

    public function testOneStepThatDropsStopsItToo(): void
    {
        $bad = $this->folder->migration("yield Table::alter('users')->dropColumn('name');");

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("{$bad->path}, step 1: It drops a column");

        new Plan(new Target(new PostgresDialect('18')), [$bad], [Rule::RightDatabase]);
    }

    public function testItTakesADropWhereThatRuleIsOff(): void
    {
        $file = $this->folder->migration("yield Table::alter('users')->dropColumn('name');");

        $plan = new Plan(new Target(new PostgresDialect('18')), [$file], [Rule::NoDrop]);

        $this->assertSame([Rule::NoDrop], $plan->off);
        $this->assertSame('ALTER TABLE "users" DROP COLUMN "name"', $plan->migrations[0]->steps[0]->statements[0]->sql);
    }

    public function testItKnowsTheTablesThatHaveNoTransactions(): void
    {
        $file = $this->folder->migration("yield Update::create()->table('logs')->set('a', 1);");
        $target = new Target(new MariaDbDialect('12.3'));

        $this->assertTrue(new Plan($target, [$file])->migrations[0]->inTransaction);
        $this->assertFalse(new Plan($target, [$file], [], ['logs'])->migrations[0]->inTransaction);
    }

    public function testWhatIsWrongInADownStopsItToo(): void
    {
        $bad = $this->folder->migration("yield new RawSql('SELECT 1');", down: 'yield 1;');

        $this->expectExceptionObject(new InvalidMigrationException("{$bad->path}, step 1 of down(): A step is a builder of a statement, or a RawSql, and this is int."));

        new Plan(new Target(new MariaDbDialect('12.3')), [$bad]);
    }

    /** What undoes a table made drops it, and the rule is about what a run does. */
    public function testWhatUndoesAMigrationCanDrop(): void
    {
        $file = $this->folder->migration("yield Table::create('a')->column(Column::create('id', DataType::Int));");

        $this->assertSame('DROP TABLE `a`', new Plan(new Target(new MariaDbDialect('12.3')), [$file])->migrations[0]->reversal()->statements()[0]->sql);
    }

    public function testItKnowsWhetherTheServerIsStrict(): void
    {
        $column = "Column::create('b', DataType::Int)";
        $file = $this->folder->migration("yield Table::alter('a')->modifyColumn({$column}, {$column}->nullable(false));");
        $target = new Target(new MariaDbDialect('12.3'));

        $this->assertFalse(new Plan($target, [$file], [Rule::NoDrop])->migrations[0]->reversal()->erases);
        $this->assertTrue(new Plan($target, [$file], [Rule::StrictMode])->migrations[0]->reversal()->erases);
    }

    public function testWithNothingPendingItIsEmpty(): void
    {
        $this->assertSame([], new Plan(new Target(new PostgresDialect('18')), [])->migrations);
    }
}
