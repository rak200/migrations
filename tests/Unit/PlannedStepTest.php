<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\PlannedStep;
use Rak200\Migrations\RawSql;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_map;

/**
 * @internal
 */
#[CoversClass(PlannedStep::class)]
final class PlannedStepTest extends TestCase
{
    public function testABuilderThatWritesRowsBindsItsValues(): void
    {
        $update = Update::create()->table('users')->set('note', 'a ? b')->where(Expr::sql('data ?? {key}', key: 'plan'));
        $step = new PlannedStep($update, self::postgres());

        $this->assertSame($update, $step->source);
        $this->assertSame(['UPDATE "users" SET "note" = ? WHERE data ?? ?'], self::sql($step));
        $this->assertSame(['a ? b', 'plan'], $step->statements[0]->parameters);
    }

    public function testABuilderOfATableTakesAsManyStatementsAsItsEngineNeeds(): void
    {
        $table = Table::create('users')->column(Column::create('id', DataType::Int))->index(Index::create('ix')->columns(['id']));

        $this->assertSame(['CREATE TABLE `users` (`id` INT NULL, INDEX `ix` (`id`))'], self::sql(new PlannedStep($table, self::mariaDb())));
        $this->assertSame(
            ['CREATE TABLE "users" ("id" INT NULL)', 'CREATE INDEX "ix" ON "users" ("id")'],
            self::sql(new PlannedStep($table, self::postgres()))
        );
    }

    public function testABuildersQuestionMarkIsWrittenForPdoAndReadsAsItWas(): void
    {
        $step = new PlannedStep(self::index()->where(Expr::sql('data ?? {key}', key: 'a?')), self::postgres());

        $this->assertSame('CREATE INDEX "ix" ON "users" ("id") WHERE data ?? \'a?\'', $step->statements[0]->sql);
        $this->assertSame([], $step->statements[0]->parameters);
        $this->assertSame('CREATE INDEX "ix" ON "users" ("id") WHERE data ? \'a?\'', $step->statements[0]->toDebugSql());
    }

    public function testRawSqlIsTakenAsItIsForTheEngine(): void
    {
        $sql = new RawSql(mariadb: [], pgsql: ["SELECT data ?? 'a'", 'SELECT 2']);
        $step = new PlannedStep($sql, self::postgres());

        $this->assertSame($sql, $step->source);
        $this->assertSame(["SELECT data ?? 'a'", 'SELECT 2'], self::sql($step));
        $this->assertSame("SELECT data ? 'a'", $step->statements[0]->toDebugSql());
        $this->assertSame([], new PlannedStep($sql, self::mariaDb())->statements);
    }

    #[DataProvider('strangers')]
    public function testItRefusesWhatIsNotAStep(mixed $source, string $type): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs("A step is a builder of a statement, or a RawSql, and this is {$type}.");

        new PlannedStep($source, self::mariaDb());
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function strangers(): iterable
    {
        yield 'a string' => ['DROP TABLE users', 'string'];

        yield 'a list of steps' => [[new RawSql(mariadb: 'SELECT 1')], 'array'];

        yield 'a part of a statement' => [Column::create('id', DataType::Int), Column::class];
    }

    #[DataProvider('unbound')]
    public function testItRefusesAPlaceholderWithNoValue(RawSql|Statement $source, Target $target, int $placeholders, int $values): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs("Its placeholders and its values do not match, {$placeholders} to {$values}: outside quotes, PDO takes each ? and each :name for a placeholder. PostgreSQL's ? operator is written ??.");

        new PlannedStep($source, $target);
    }

    /** @return iterable<string, array{RawSql|Statement, Target, int, int}> */
    public static function unbound(): iterable
    {
        yield 'raw SQL, in its second statement' => [new RawSql(pgsql: ['SELECT 1', "SELECT data ? 'a'"]), self::postgres(), 1, 0];

        yield 'a definition, on MariaDB' => [Table::create('t')->column(Column::create('id', DataType::Int))->constraint(Expr::raw('CHECK (id = :id)')), self::mariaDb(), 1, 0];

        yield 'raw text in a builder that binds' => [Update::create()->table('t')->set('a', 1)->where(Expr::raw('b = ?')), self::mariaDb(), 2, 1];
    }

    public function testItRefusesAParameterThatNothingWouldFill(): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs("Expr::param('note') has no value, and nothing gives it one later: it would be NULL. Write the value, or null itself.");

        new PlannedStep(Update::create()->table('users')->set('id', Expr::param('id', 1))->set('note', Expr::param('note')), self::mariaDb());
    }

    public function testItTakesAParameterWithItsValueAndANullThatIsWritten(): void
    {
        $step = new PlannedStep(Update::create()->table('users')->set('id', Expr::param('id', 1))->set('note', null), self::mariaDb());

        $this->assertSame([1, null], $step->statements[0]->parameters);
    }

    #[DataProvider('concurrent')]
    public function testItRefusesAnIndexBuiltConcurrentlyOnPostgres(Statement $source): void
    {
        $this->assertCount(1, new PlannedStep($source, self::mariaDb())->statements);

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs('concurrently() is not supported on PostgreSQL yet: when it fails, an invalid index stays behind. Without it, writes to the table wait for the index.');

        new PlannedStep($source, self::postgres());
    }

    /** @return iterable<string, array{Statement}> */
    public static function concurrent(): iterable
    {
        yield 'created' => [self::index()->concurrently()];

        yield 'unique' => [self::index()->unique()->concurrently()];

        yield 'dropped' => [Index::drop('ix')->table('users')->concurrently()];

        yield 'added to a table' => [Table::alter('users')->addColumn(Column::create('b', DataType::Int))->index(self::index()->concurrently())];
    }

    public function testAnIndexThatOnlyNamesTheWordIsTaken(): void
    {
        $step = new PlannedStep(Index::create('CREATE INDEX CONCURRENTLY ')->table('users')->columns(['id']), self::postgres());

        $this->assertCount(1, $step->statements);
    }

    private static function index(): Index
    {
        return Index::create('ix')->table('users')->columns(['id']);
    }

    private static function mariaDb(): Target
    {
        return new Target(new MariaDbDialect('10.11'));
    }

    private static function postgres(): Target
    {
        return new Target(new PostgresDialect('15'));
    }

    /** @return list<string> */
    private static function sql(PlannedStep $step): array
    {
        return array_map(static fn (PreparedStatement $statement): string => $statement->sql, $step->statements);
    }
}
