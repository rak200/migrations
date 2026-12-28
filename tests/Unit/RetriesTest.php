<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Retries;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use RuntimeException;

use function array_fill;
use function array_map;
use function array_shift;
use function array_slice;
use function count;

/**
 * What is tried again, when, and how many times. That a statement that gave up did nothing is for the
 * database group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(Retries::class)]
final class RetriesTest extends TestCase
{
    private const string ADD = 'ALTER TABLE t ADD a INT';

    /** @var list<int> */
    private array $pauses = [];

    private string $said = '';

    /** @param list<string> $ran */
    #[DataProvider('singles')]
    public function testAStatementThatRunsIsRunOnce(Engine $engine, string $sql, array $ran): void
    {
        [$retries, $pdo] = $this->retries($engine, []);

        $retries->statement(new PreparedStatement($sql, [1]));

        $this->assertSame([$ran, [[1, PDO::PARAM_INT]], [], ''], [self::ran($pdo), $pdo->bound, $this->pauses, $this->said]);
    }

    /** @return iterable<string, array{Engine, string, list<string>}> */
    public static function singles(): iterable
    {
        $update = 'UPDATE t SET a = ?';

        yield 'one that writes rows, on MariaDB' => [Engine::MariaDB, $update, ['BEGIN', $update, 'COMMIT']];

        yield 'one with settings of its own' => [Engine::MariaDB, "SET STATEMENT max_statement_time = 1 FOR\n{$update}", ['BEGIN', "SET STATEMENT max_statement_time = 1 FOR\n{$update}", 'COMMIT']];

        yield 'another, on MariaDB' => [Engine::MariaDB, 'CALL p(?)', ['CALL p(?)']];

        yield 'one that writes rows, on PostgreSQL' => [Engine::PostgreSQL, $update, [$update]];
    }

    public function testOneThatGaveUpIsRunAgain(): void
    {
        [$retries, $pdo] = $this->retries(Engine::MariaDB, ['ALTER' => FakePdo::series(FakePdo::error('HY000', 1205), true)]);

        $retries->statement(new PreparedStatement(self::ADD));

        $this->assertSame([self::ADD, self::ADD], self::ran($pdo));
        $this->assertSame([[1], "Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n"], [$this->pauses, $this->said]);
    }

    public function testItGivesUpForGoodTheFourthTime(): void
    {
        $last = FakePdo::error('55P03', 7, 'the last');
        [$retries, $pdo] = $this->retries(Engine::PostgreSQL, ['ALTER' => FakePdo::series(FakePdo::error('55P03', 7), FakePdo::error('55P03', 7), FakePdo::error('55P03', 7), $last)]);

        $this->assertSame($last, self::failure(static fn () => $retries->statement(new PreparedStatement(self::ADD))));
        $this->assertSame([[self::ADD, self::ADD, self::ADD, self::ADD], [1, 2, 4]], [self::ran($pdo), $this->pauses]);
        $this->assertStringEndsWith("It tries again in 2 s.\nAnother session has a lock that it needs, so it gave up. It tries again in 4 s.\n", $this->said);
    }

    #[DataProvider('errors')]
    public function testOnlyAWaitThatEndedIsTriedAgain(Engine $engine, PDOException $error, bool $isTriedAgain): void
    {
        [$retries] = $this->retries($engine, ['ALTER' => FakePdo::series($error, true)]);

        $failure = self::failure(static fn () => $retries->statement(new PreparedStatement(self::ADD)));

        $this->assertSame([$isTriedAgain ? null : $error, $isTriedAgain ? [1] : []], [$failure, $this->pauses]);
        $this->assertSame($isTriedAgain, Retries::gaveUp($error));
    }

    /** @return iterable<string, array{Engine, PDOException, bool}> */
    public static function errors(): iterable
    {
        yield 'the limit, on MariaDB' => [Engine::MariaDB, FakePdo::error('HY000', 1205), true];

        yield 'a deadlock, on MariaDB' => [Engine::MariaDB, FakePdo::error('40001', 1213), true];

        yield 'the limit, on PostgreSQL' => [Engine::PostgreSQL, FakePdo::error('55P03', 7), true];

        yield 'a deadlock, on PostgreSQL' => [Engine::PostgreSQL, FakePdo::error('40P01', 7), true];

        yield 'one that was stopped, on MariaDB' => [Engine::MariaDB, FakePdo::error('70100', 1317), false];

        yield 'one that was stopped, on PostgreSQL' => [Engine::PostgreSQL, FakePdo::error('57014', 7), false];

        yield 'one that PDO gives no code of' => [Engine::MariaDB, new PDOException('There is no active transaction'), false];
    }

    public function testOnlyAnErrorOfTheServerCanSayThatItGaveUp(): void
    {
        $this->assertFalse(Retries::gaveUp(null));
        $this->assertFalse(Retries::gaveUp(new RuntimeException('no', 1205)));
    }

    /** @param list<float> $times */
    #[DataProvider('times')]
    public function testWhatTookLongIsNotDoneAgain(array $times, bool $isTriedAgain): void
    {
        [$retries] = $this->retries(Engine::PostgreSQL, ['ALTER' => FakePdo::series(FakePdo::error('55P03', 7), true)], static function () use (&$times): float {
            return (float) array_shift($times);
        });

        $this->assertSame($isTriedAgain, self::failure(static fn () => $retries->statement(new PreparedStatement(self::ADD))) === null);
    }

    /** @return iterable<string, array{list<float>, bool}> */
    public static function times(): iterable
    {
        yield 'five seconds' => [[100.0, 105.0, 0.0], true];

        yield 'a little more' => [[100.0, 105.1, 0.0], false];
    }

    public function testRowsThatStayedAreNotWrittenTwice(): void
    {
        $error = FakePdo::error('HY000', 1205);
        [$retries, $pdo] = $this->retries(Engine::MariaDB, ['INSERT' => $error, 'SHOW WARNINGS' => [['Code' => 1205], ['Code' => 1196]]]);

        $this->assertSame($error, self::failure(static fn () => $retries->statement(new PreparedStatement('INSERT INTO a SELECT * FROM b'))));
        // Only the end of the transaction says it of every table.
        $this->assertSame([['BEGIN', 'INSERT INTO a SELECT * FROM b', 'ROLLBACK', 'SHOW WARNINGS'], []], [self::ran($pdo), $this->pauses]);
    }

    /** @param list<int> $warnings */
    #[DataProvider('warnings')]
    public function testMariaDbWarnsOfRowsThatStay(array $warnings, bool $stay): void
    {
        [$retries] = $this->retries(Engine::MariaDB, ['SHOW WARNINGS' => array_map(static fn (int $code): array => ['Code' => $code], $warnings)]);

        $this->assertSame($stay, $retries->hasLeftRows());
        $this->assertSame(!$stay, $retries->leftNothing(new PreparedStatement('INSERT INTO t VALUES (1)')));
        $this->assertTrue($retries->leftNothing(new PreparedStatement(self::ADD)), 'It is no rows that this one could leave.');
    }

    /** @return iterable<string, array{list<int>, bool}> */
    public static function warnings(): iterable
    {
        yield 'none' => [[], false];

        yield 'others' => [[1213, 1364], false];

        yield 'that one' => [[1196], true];

        yield 'that one, after another' => [[1213, 1196], true];

        yield 'many, and room for one more' => [array_fill(0, 63, 1364), false];

        yield 'so many that it can be missing' => [array_fill(0, 64, 1364), true];
    }

    public function testPostgreSqlUndoesEveryRow(): void
    {
        [$retries, $pdo] = $this->retries(Engine::PostgreSQL, []);

        $this->assertFalse($retries->hasLeftRows());
        $this->assertSame([], self::ran($pdo));
    }

    /** What it says of them is what the database group sees the servers do. */
    #[DataProvider('statements')]
    public function testOnlyWhatIsDoneWholeIsTriedAgain(string $sql, bool $isWhole, Engine $engine): void
    {
        $error = $engine === Engine::MariaDB ? FakePdo::error('HY000', 1205) : FakePdo::error('55P03', 7);
        [$retries] = $this->retries($engine, [$sql => FakePdo::series($error, true), 'SHOW WARNINGS' => []]);

        $this->assertSame([$isWhole, $isWhole], [
            $retries->leftNothing(new PreparedStatement($sql)),
            self::failure(static fn () => $retries->statement(new PreparedStatement($sql))) === null,
        ]);
    }

    /** @return iterable<string, array{string, bool, Engine}> */
    public static function statements(): iterable
    {
        $whole = [
            'ALTER TABLE t ADD a INT, ADD b INT',
            "/* why */\n  alter table t force",
            'CREATE INDEX i ON t (a, b)',
            'CREATE OR REPLACE VIEW v AS SELECT 1, 2',
            'CREATE TABLE t (a INT, b INT)',
            'CREATE USER u',
            'DROP INDEX i ON t',
            'DROP TABLE t',
            'DROP VIEW v',
            'GRANT SELECT, INSERT ON t TO u',
            'RENAME TABLE t TO u, u TO v',
            'REVOKE SELECT ON t FROM u',
            'SET GLOBAL a = 1, b = 2',
            'TRUNCATE t',
            // What writes rows, when no warning says that some stay.
            'DELETE FROM t',
            'INSERT INTO t VALUES (1), (2)',
            "LOAD DATA INFILE 'a' INTO TABLE t",
            "LOAD XML INFILE 'a' INTO TABLE t",
            'REPLACE INTO t VALUES (1)',
            'SELECT writes()',
            'UPDATE t SET a = 1, b = 2',
            'WITH q AS (SELECT 1) DELETE FROM t',
            'SET STATEMENT a = 1, b = 2 FOR UPDATE t SET a = 1',
        ];
        $parts = [
            // What a program does, or does not say what it does.
            'BEGIN NOT ATOMIC UPDATE t SET a = 1; END',
            'CALL p()',
            '/* ALTER */ CALL p()',
            'SET STATEMENT a = 1 FOR CALL p()',
            "EXECUTE IMMEDIATE 'CALL p()'",
            'IF 1 THEN UPDATE t SET a = 1; END IF',
            // Labels.
            'ALTERED: BEGIN END',
            'INSERTED: BEGIN END',
            // Lists.
            'ALTER USER u, v ACCOUNT LOCK',
            'CREATE ROLE r, s',
            'CREATE USER u, v',
            'DROP ROLE r, s',
            'DROP SEQUENCE s, t',
            'DROP TABLE t, u',
            'DROP TABLES t, u',
            'DROP TEMPORARY TABLE t, u',
            'DROP USER u, v',
            'DROP VIEW v, w',
            'GRANT SELECT ON t TO u, v',
            'GRANT r TO u',
            'RENAME USER u TO v, w TO x',
            'REVOKE ALL PRIVILEGES, GRANT OPTION FROM u',
            // What goes with its tables, or first.
            'CREATE OR REPLACE DATABASE d',
            'CREATE OR REPLACE ROLE r',
            'CREATE OR REPLACE SCHEMA d',
            'CREATE OR REPLACE SEQUENCE s',
            'CREATE OR REPLACE TABLE t (a INT)',
            'CREATE OR REPLACE TEMPORARY TABLE t (a INT)',
            'CREATE OR REPLACE USER u',
            'DROP DATABASE d',
            'DROP SCHEMA d',
        ];

        foreach ($whole as $sql) {
            yield "{$sql}, on MariaDB" => [$sql, true, Engine::MariaDB];
        }

        foreach ($parts as $sql) {
            yield "{$sql}, on MariaDB" => [$sql, false, Engine::MariaDB];
        }

        foreach (['ALTER TABLE t ADD a INT', 'CREATE INDEX "concurrently" ON t (a)', 'DROP TABLE t, u', 'DOES: SELECT 1', 'INSERT INTO t VALUES (1)', 'VACUUM t'] as $sql) {
            yield "{$sql}, on PostgreSQL" => [$sql, true, Engine::PostgreSQL];
        }

        foreach (['CREATE INDEX CONCURRENTLY i ON t (a)', 'drop index concurrently i', 'CALL p()', "/* why */\n  DO $$ BEGIN END $$", 'DROP DATABASE d'] as $sql) {
            yield "{$sql}, on PostgreSQL" => [$sql, false, Engine::PostgreSQL];
        }
    }

    public function testATransactionIsKeptWhenItsWorkIsDone(): void
    {
        [$retries, $pdo] = $this->retries(Engine::MariaDB, []);

        $this->assertSame('what it gives', $retries->transaction(static function () use ($pdo): string {
            $pdo->run('the work');

            return 'what it gives';
        }));

        $this->assertSame([['BEGIN', 'the work', 'COMMIT'], []], [self::ran($pdo), $this->pauses]);
    }

    public function testATransactionThatLeftRowsIsNotDoneAgain(): void
    {
        $error = FakePdo::error('40001', 1213);
        [$retries, $pdo] = $this->retries(Engine::MariaDB, ['SHOW WARNINGS' => [['Code' => 1196]]]);

        $this->assertSame($error, self::failure(static fn () => $retries->transaction(static fn () => throw $error)));
        $this->assertSame([['BEGIN', 'ROLLBACK', 'SHOW WARNINGS'], []], [self::ran($pdo), $this->pauses]);
    }

    public function testATransactionIsAllDoneAgain(): void
    {
        [$retries, $pdo] = $this->retries(Engine::MariaDB, ['the wait' => FakePdo::series(FakePdo::error('HY000', 1205), true), 'SHOW WARNINGS' => []]);

        $retries->transaction(static function () use ($pdo): void {
            $pdo->run('the work');
            $pdo->run('the wait');
        });

        $this->assertSame(['BEGIN', 'the work', 'the wait', 'ROLLBACK', 'SHOW WARNINGS', 'BEGIN', 'the work', 'the wait', 'COMMIT'], self::ran($pdo));
        $this->assertSame([1], $this->pauses);
    }

    public function testAnErrorOfPhpUndoesTheTransactionToo(): void
    {
        $error = new RuntimeException('It cannot be.');
        [$retries, $pdo] = $this->retries(Engine::PostgreSQL, []);

        $this->assertSame($error, self::failure(static fn () => $retries->transaction(static fn () => throw $error)));
        $this->assertSame([['BEGIN', 'ROLLBACK'], []], [self::ran($pdo), $this->pauses]);
    }

    public function testATransactionThatIsOverHidesNoError(): void
    {
        $error = FakePdo::error('23503', 7);
        [$retries] = $this->retries(Engine::PostgreSQL, ['COMMIT' => $error, 'ROLLBACK' => new PDOException('There is no active transaction')]);

        $this->assertSame($error, self::failure(static fn () => $retries->transaction(static function (): void {})));
    }

    public function testATransactionThatDoesNotOpenIsAnError(): void
    {
        $error = FakePdo::error('HY000', 2006);
        [$retries, $pdo] = $this->retries(Engine::MariaDB, ['BEGIN' => $error]);

        $this->assertSame($error, self::failure(static fn () => $retries->transaction(static function (): void {})));
        $this->assertSame(['BEGIN'], self::ran($pdo));
    }

    /** @param Closure(): mixed $run */
    private static function failure(Closure $run): ?RuntimeException
    {
        try {
            $run();
        } catch (RuntimeException $error) {
            return $error;
        }

        return null;
    }

    /**
     * @param array<string, Answer|Closure(): Answer> $answers
     * @param null|Closure(): float                   $clock
     *
     * @return array{Retries, FakePdo}
     */
    private function retries(Engine $engine, array $answers, ?Closure $clock = null): array
    {
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $pdo = match ($engine) {
            Engine::MariaDB => new FakePdo('mysql', '12.3.4-MariaDB-ubu2404', $answers + ['SELECT CONCAT' => 'db-1/app']),
            Engine::PostgreSQL => new FakePdo('pgsql', '18.7', $answers + ['SELECT CONCAT' => '7412/app']),
        };

        return [new Retries(new Database(new Connection($pdo, 'production'), $policy), function (string $text): void {
            $this->said .= $text;
        }, function (int $seconds): void {
            $this->pauses[] = $seconds;
            count($this->pauses) < 9 || throw new LogicException('It does not end.');
        }, $clock), $pdo];
    }

    /** @return list<string> what ran after the connection was set */
    private static function ran(FakePdo $pdo): array
    {
        return array_slice(array_map(static fn (array $ran): string => $ran[0], $pdo->ran), $pdo->getAttribute(FakePdo::ATTR_DRIVER_NAME) === 'mysql' ? 4 : 3);
    }
}
