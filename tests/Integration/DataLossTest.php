<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\DataLoss;
use Rak200\Migrations\Engine;
use Rak200\Migrations\PlannedStep;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;

use function in_array;

/**
 * That a server does lose what a step can erase, and that what counts as harmless is: the values stay as they
 * were, or the server refuses the step.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers do; what is said of each step is the unit suite's
#[Group('database')]
final class DataLossTest extends DatabaseTestCase
{
    private const string KEPT = 'kept';

    private const string REFUSED = 'refused';

    private const string LOST = 'lost';

    /** @param list<string> $before what makes the table `t`, with a row */
    #[DataProvider('steps')]
    public function testWhatEachServerDoes(Engine $engine, array $before, Statement $step, string $outcome, bool $isStrict = true): void
    {
        $this->assertOutcome($outcome, $this->database($engine, $isStrict), $before, $step, $isStrict);
    }

    /** @return iterable<string, array{0: Engine, 1: list<string>, 2: Statement, 3: string, 4?: bool}> */
    public static function steps(): iterable
    {
        $change = static fn (Column $to, Column $from): Table => Table::alter('t')->modifyColumn($to, $from);
        $int = static fn (): Column => Column::create('a', DataType::Int);
        $id = static fn (): Column => Column::create('id', DataType::Int)->nullable(false);
        $price = static fn (int $scale): Column => Column::create('a', DataType::Decimal)->precision(10, $scale);

        foreach (Engine::cases() as $engine) {
            yield "digits that do not fit, on {$engine->name}" => [$engine, ['CREATE TEMPORARY TABLE t (a DECIMAL(10, 4))', 'INSERT INTO t VALUES (1.2345)'], $change($price(2), $price(4)), self::LOST];

            yield "a default and a comment, on {$engine->name}" => [$engine, ['CREATE TEMPORARY TABLE t (a INT)', 'INSERT INTO t VALUES (NULL)'], $change($int()->default(1)->comment('x'), $int()), self::KEPT];

            yield "a column that takes NULL, on {$engine->name}" => [$engine, ['CREATE TEMPORARY TABLE t (a INT NOT NULL)', 'INSERT INTO t VALUES (0)'], $change($int(), $int()->nullable(false)), self::KEPT];
        }

        yield 'a NULL that is no number, on a server that is not strict' => [Engine::MariaDB, ['CREATE TEMPORARY TABLE t (a INT)', 'INSERT INTO t VALUES (NULL)'], $change($int()->nullable(false), $int()), self::LOST, false];

        yield 'a 0 in a column that numbers its rows now' => [Engine::MariaDB, ['CREATE TEMPORARY TABLE t (id INT PRIMARY KEY)', 'INSERT INTO t VALUES (0)'], $change($id()->autoIncrement(), $id()), self::LOST];

        yield 'a 0 in a column that does no more' => [Engine::MariaDB, ['CREATE TEMPORARY TABLE t (id INT AUTO_INCREMENT PRIMARY KEY)', 'INSERT INTO t VALUES (7)', 'UPDATE t SET id = 0'], $change($id(), $id()->autoIncrement()), self::KEPT];

        yield 'what someone wrote, in a column that the server fills now' => [Engine::MariaDB, ['CREATE TEMPORARY TABLE t (id INT, a INT)', 'INSERT INTO t VALUES (1, 100)'], $change($int()->generatedAs(Expr::raw('id + 1'), true), $int()), self::LOST];

        yield 'a view that is the type of a column, with CASCADE' => [Engine::PostgreSQL, ['CREATE VIEW v AS SELECT 1 AS b', 'CREATE TABLE t (id INT, a v)', 'INSERT INTO t VALUES (1, ROW(2))'], View::drop('v')->cascade(), self::LOST];

        yield 'the same, without it' => [Engine::PostgreSQL, ['CREATE VIEW v AS SELECT 1 AS b', 'CREATE TABLE t (id INT, a v)', 'INSERT INTO t VALUES (1, ROW(2))'], View::drop('v'), self::REFUSED];

        yield 'a type of a column, with CASCADE' => [Engine::PostgreSQL, ["CREATE TYPE m AS ENUM ('x')", 'CREATE TABLE t (id INT, a m)', "INSERT INTO t VALUES (1, 'x')"], EnumType::drop('m')->cascade(), self::LOST];

        yield 'the same type, without it' => [Engine::PostgreSQL, ["CREATE TYPE m AS ENUM ('x')", 'CREATE TABLE t (id INT, a m)', "INSERT INTO t VALUES (1, 'x')"], EnumType::drop('m'), self::REFUSED];

        yield 'a schema with a table' => [Engine::PostgreSQL, ['CREATE SCHEMA s', 'CREATE TABLE s.t (a INT)', 'SET LOCAL search_path = s'], Schema::drop('s'), self::REFUSED];

        yield 'an index that a foreign key needs, with CASCADE' => [Engine::PostgreSQL, ['CREATE TABLE t (id INT)', 'CREATE UNIQUE INDEX u ON t (id)', 'CREATE TABLE c (id INT REFERENCES t (id))', 'INSERT INTO t VALUES (1)', 'INSERT INTO c VALUES (1)'], Index::drop('u')->cascade(), self::KEPT];
    }

    /** MariaDB writes the time of now over it in the first two, and says nothing. */
    #[DataProvider('engines')]
    public function testANullIsRefusedInEachTypeButATimeOnMariaDb(Engine $engine): void
    {
        $database = $this->database($engine);

        foreach (DataType::cases() as $type) {
            // PostgreSQL has no type by these names.
            if ($engine === Engine::PostgreSQL && in_array($type, [DataType::Enum, DataType::Set], true)) {
                continue;
            }

            $column = Column::create('a', $type)
                ->length(in_array($type, [DataType::Char, DataType::VarChar], true) ? 10 : null)
                ->values(in_array($type, [DataType::Enum, DataType::Set], true) ? ['x'] : [])
            ;
            $isTime = in_array($type, [DataType::Timestamp, DataType::TimestampTz], true);

            $this->assertOutcome(
                $engine === Engine::MariaDB && $isTime ? self::LOST : self::REFUSED,
                $database,
                ["CREATE TEMPORARY TABLE t (a {$database->target->dialect->columnType($column)} NULL)", 'INSERT INTO t VALUES (NULL)'],
                Table::alter('t')->modifyColumn((clone $column)->nullable(false), $column),
                message: $type->name
            );
        }
    }

    /** @param list<string> $before */
    private function assertOutcome(string $expected, Database $database, array $before, Statement $step, bool $isStrict = true, string $message = ''): void
    {
        $pdo = $database->pdo;
        $planned = new PlannedStep($step, $database->target);
        $hasUndo = $database->target->engine === Engine::PostgreSQL;
        $pdo->exec($hasUndo ? 'BEGIN' : 'DROP TEMPORARY TABLE IF EXISTS t');

        foreach ([...$before, ...($hasUndo ? ['SAVEPOINT made'] : [])] as $sql) {
            $pdo->exec($sql);
        }

        $was = self::rows($pdo);

        try {
            foreach ($planned->statements as $statement) {
                $database->execute($statement);
            }

            $end = self::KEPT;
        } catch (PDOException) {
            $end = self::REFUSED;
            $hasUndo && $pdo->exec('ROLLBACK TO made');
        }

        $outcome = self::rows($pdo) === $was ? $end : self::LOST;
        $hasUndo && $pdo->exec('ROLLBACK');

        $this->assertSame([$expected, $expected === self::LOST], [$outcome, DataLoss::isPossible($planned, $database->target, $isStrict)], $message);
    }

    /** @return array<mixed> all that is in the table */
    private static function rows(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT * FROM t');
        self::assertNotFalse($rows);

        return $rows->fetchAll(PDO::FETCH_NUM);
    }

    /** A connection with the settings of a run. */
    private function database(Engine $engine, bool $isStrict = true): Database
    {
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase, ...($isStrict ? [] : [Rule::StrictMode]));
        $database = new Database(new Connection($this->connect($engine), 'test'), $policy);
        $database->set();

        return $database;
    }
}
