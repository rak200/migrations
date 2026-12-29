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
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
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

    #[DataProvider('transactions')]
    public function testRawSqlOpensAndEndsNoTransaction(string $sql, Target $target): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs('It opens or ends a transaction, and the run does that itself, with its history. Leave it out.');

        // In any place of its list.
        new PlannedStep(new RawSql(['SELECT 1', $sql], ['SELECT 1', $sql]), $target);
    }

    /** @return iterable<string, array{string, Target}> */
    public static function transactions(): iterable
    {
        $both = ['BEGIN', 'BEGIN WORK', 'START TRANSACTION', 'COMMIT', 'COMMIT WORK', 'ROLLBACK', 'rollback work', "/* why */\n  commit"];
        $mariaDb = ['ROLLBACK AND CHAIN', 'START TRANSACTION WITH CONSISTENT SNAPSHOT', "XA START 'a'", 'SET autocommit = 0', 'SET SESSION autocommit = 0', 'SET @a = 1, @@session.autocommit = 0', 'SET @@autocommit=0', 'SET GLOBAL AUTOCOMMIT = 0'];
        $postgreSql = ['BEGIN ISOLATION LEVEL SERIALIZABLE', 'END', 'END TRANSACTION', 'ABORT', 'ROLLBACK TRANSACTION', "PREPARE TRANSACTION 'a'", "COMMIT PREPARED 'a'", "ROLLBACK PREPARED 'a'"];

        foreach ([...$both, ...$mariaDb] as $sql) {
            yield "{$sql}, on MariaDB" => [$sql, self::mariaDb()];
        }

        foreach ([...$both, ...$postgreSql] as $sql) {
            yield "{$sql}, on PostgreSQL" => [$sql, self::postgres()];
        }
    }

    #[DataProvider('noTransactions')]
    public function testRawSqlThatOnlyLooksLikeItIsTaken(string $sql, Target $target): void
    {
        $this->assertSame([$sql], self::sql(new PlannedStep(new RawSql($sql, $sql), $target)));
    }

    /** @return iterable<string, array{string, Target}> */
    public static function noTransactions(): iterable
    {
        $both = ['SAVEPOINT a', 'ROLLBACK TO a', 'ROLLBACK WORK TO SAVEPOINT a', 'RELEASE SAVEPOINT a', "SELECT 'COMMIT'", '/* COMMIT */ SELECT 1', 'CREATE PROCEDURE p() COMMIT', 'BEGINNING', 'COMMITTED'];
        $mariaDb = ['BEGIN NOT ATOMIC SELECT 1; END', 'SET @autocommit = 0', 'SET no_autocommit = 0', 'SET a_autocommit_b = 0', 'SELECT @@autocommit', 'END'];
        $postgreSql = ['ROLLBACK TRANSACTION TO a', 'PREPARE a AS SELECT 1', 'SET autocommit = 0', 'XA', 'LOCK TABLE a'];

        foreach ([...$both, ...$mariaDb] as $sql) {
            yield "{$sql}, on MariaDB" => [$sql, self::mariaDb()];
        }

        foreach ([...$both, ...$postgreSql] as $sql) {
            yield "{$sql}, on PostgreSQL" => [$sql, self::postgres()];
        }
    }

    public function testRawSqlTakesNoTablesForItselfOnMariaDb(): void
    {
        foreach (['LOCK TABLES a WRITE', 'lock table a read', "-- why\nLOCK TABLES a WRITE"] as $sql) {
            try {
                new PlannedStep(new RawSql($sql), self::mariaDb());
                $this->fail("{$sql} was taken.");
            } catch (InvalidMigrationException $error) {
                $this->assertSame('With LOCK TABLES, MariaDB lets a session use no other table than the ones it locks, and the run writes to its history. Leave it out.', $error->getMessage());
            }
        }

        foreach (['SELECT "LOCK TABLES"', 'UNLOCK TABLES'] as $sql) {
            $this->assertSame([$sql], self::sql(new PlannedStep(new RawSql($sql), self::mariaDb())));
        }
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

    public function testItsBuilderSaysWhatUndoesIt(): void
    {
        $step = new PlannedStep(Table::alter('users')->addColumn(Column::create('a', DataType::Int))->index(self::index()), self::postgres());

        $this->assertSame(['DROP INDEX "ix"', 'ALTER TABLE "users" DROP COLUMN "a"'], self::sql($step->reverse(self::postgres())));
    }

    public function testWithNothingToRunThereIsNothingToUndo(): void
    {
        $step = new PlannedStep(new RawSql(mariadb: [], pgsql: 'SELECT 1'), self::mariaDb());

        $this->assertSame([], $step->reverse(self::mariaDb())->statements);
    }

    #[DataProvider('irreversible')]
    public function testItSaysWhyNothingUndoesIt(RawSql|Statement $source, string $message): void
    {
        $step = new PlannedStep($source, self::mariaDb());

        $this->expectExceptionObject(new IrreversibleException($message));

        $step->reverse(self::mariaDb());
    }

    /** @return iterable<string, array{RawSql|Statement, string}> */
    public static function irreversible(): iterable
    {
        $older = 'With IF NOT EXISTS, what is there can be older than the migration, and it would be dropped too.';

        yield 'raw SQL' => [new RawSql('SELECT 1'), 'Raw SQL does not say what undoes it.'];

        yield 'a builder of rows' => [Update::create()->table('users')->set('a', 1), 'A builder that reads or writes rows does not say what undoes it.'];

        yield 'what its builder does not hold' => [Table::drop('users'), 'DROP TABLE holds no definition of users, so it cannot be reversed.'];

        yield 'a privilege' => [Grant::create(Privilege::Select)->on('users')->to('app'), 'GRANT does not hold which of its privileges the users had already, and a REVOKE would take those too.'];

        yield 'a table that can be older' => [Table::create('users')->ifNotExists()->column(Column::create('id', DataType::Int)), $older];

        yield 'an index that can be older, beside a column' => [Table::alter('users')->index(self::index()->ifNotExists())->addColumn(Column::create('a', DataType::Int)), $older];
    }

    /** An index of a new table is as new as the table, and a name is only a name. */
    public function testWhatIsNewIsUndoneWhateverItsNameIs(): void
    {
        $table = Table::create('IF EXISTS')->column(Column::create('id', DataType::Int))->index(self::index()->table('IF EXISTS')->ifNotExists());

        $this->assertSame(['DROP TABLE "IF EXISTS"'], self::sql(new PlannedStep($table, self::postgres())->reverse(self::postgres())));
    }

    private static function index(): Index
    {
        return Index::create('ix')->table('users')->columns(['id']);
    }

    private static function mariaDb(): Target
    {
        return new Target(new MariaDbDialect('12.3'));
    }

    private static function postgres(): Target
    {
        return new Target(new PostgresDialect('18'));
    }

    /** @return list<string> */
    private static function sql(PlannedStep $step): array
    {
        return array_map(static fn (PreparedStatement $statement): string => $statement->sql, $step->statements);
    }
}
