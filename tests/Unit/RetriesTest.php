<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use LogicException;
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

    public function testAStatementThatRunsIsRunOnce(): void
    {
        [$retries, $pdo] = $this->retries(Engine::MariaDB, ['UPDATE t' => 7]);

        $this->assertSame(7, $retries->statement(new PreparedStatement('UPDATE t SET a = ?', [1]))->rowCount());
        $this->assertSame([['UPDATE t SET a = ?'], [], ''], [self::ran($pdo), $this->pauses, $this->said]);
    }

    public function testOneThatGaveUpIsRunAgain(): void
    {
        [$retries, $pdo] = $this->retries(Engine::MariaDB, ['ALTER' => FakePdo::series(FakePdo::error('HY000', 1205), 7), 'SHOW WARNINGS' => [['Code' => 1205]]]);

        $this->assertSame(7, $retries->statement(new PreparedStatement(self::ADD))->rowCount());
        $this->assertSame([self::ADD, 'SHOW WARNINGS', self::ADD], self::ran($pdo));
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
        [$retries] = $this->retries($engine, ['ALTER' => FakePdo::series($error, true), 'SHOW WARNINGS' => []]);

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
        $this->assertSame([['INSERT INTO a SELECT * FROM b', 'SHOW WARNINGS'], []], [self::ran($pdo), $this->pauses]);
    }

    #[DataProvider('statements')]
    public function testOnlyWhatIsDoneWholeIsTriedAgain(string $sql, bool $isWhole, Engine $engine = Engine::MariaDB): void
    {
        $error = $engine === Engine::MariaDB ? FakePdo::error('HY000', 1205) : FakePdo::error('55P03', 7);
        [$retries] = $this->retries($engine, [$sql => FakePdo::series($error, true), 'SHOW WARNINGS' => []]);

        $this->assertSame($isWhole, self::failure(static fn () => $retries->statement(new PreparedStatement($sql))) === null);
    }

    /** @return iterable<string, array{0: string, 1: bool, 2?: Engine}> */
    public static function statements(): iterable
    {
        yield 'an index made CONCURRENTLY' => ['CREATE INDEX CONCURRENTLY i ON t (a)', false, Engine::PostgreSQL];

        yield 'one with that name' => ['CREATE INDEX "concurrently" ON t (a)', true, Engine::PostgreSQL];

        foreach (['ALTER TABLE t FORCE', 'CREATE INDEX i ON t (a)', 'DROP INDEX i ON t', 'RENAME TABLE t TO u', 'TRUNCATE t', 'INSERT INTO t VALUES (1)', 'REPLACE INTO t VALUES (1)', 'UPDATE t SET a = 1', 'DELETE FROM t', 'WITH q AS (SELECT 1) DELETE FROM t', "/* why */\n  alter table t force"] as $sql) {
            yield $sql => [$sql, true];
        }

        foreach (['CALL p()', 'BEGIN NOT ATOMIC UPDATE t SET a = 1; END', "EXECUTE IMMEDIATE 'CALL p()'", '/* ALTER */ CALL p()', 'IF 1 THEN UPDATE t SET a = 1; END IF', 'ALTERED: BEGIN END'] as $sql) {
            yield $sql => [$sql, false];
        }
    }

    public function testATransactionIsKeptWhenItsWorkIsDone(): void
    {
        [$retries, $pdo] = $this->retries(Engine::MariaDB, []);

        $retries->transaction(static function () use ($pdo): void {
            $pdo->run('the work');
        });

        $this->assertSame([['BEGIN', 'the work', 'COMMIT'], []], [self::ran($pdo), $this->pauses]);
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
        return array_slice(array_map(static fn (array $ran): string => $ran[0], $pdo->ran), $pdo->getAttribute(FakePdo::ATTR_DRIVER_NAME) === 'mysql' ? 3 : 2);
    }
}
