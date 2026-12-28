<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Run;
use Rak200\Migrations\RunLock;
use Rak200\Migrations\Tests\Fixtures\FakePdo;

use function array_slice;

/**
 * What it asks, and what it makes of the answers. That the servers do it is for the database group to
 * prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(RunLock::class)]
final class RunLockTest extends TestCase
{
    /** How the statement that looks for the run starts. */
    private const string MARIADB_HOLDER = 'SELECT l.session, p.user';

    private const string PGSQL_HOLDER = 'SELECT l.pid AS session';

    /** A run that executes nothing now, as MariaDB shows it. */
    private const array IDLE = ['session' => 61, 'user' => 'deployer', 'host' => '10.0.0.5:51234', 'shown' => 1, 'sql' => null, 'statement' => 900, 'seconds' => '0.0120', 'waits' => null];

    /** The name has to stay the same from one release to the next, or two of them could run at once. */
    #[DataProvider('names')]
    public function testItIsNamedAfterTheHistory(Engine $engine, Policy $policy, string $take, string $release, string $name): void
    {
        [$lock, $pdo] = self::lock($engine, [$take => true], $policy);

        $lock->take();
        $lock->release();

        $this->assertFalse($lock->isOff);
        $this->assertSame([[$take, [$name]], [$release, [$name]]], self::ran($pdo));
    }

    /** @return iterable<string, array{Engine, Policy, string, string, string}> */
    public static function names(): iterable
    {
        $mariaDb = ['SELECT GET_LOCK(?, 0)', 'SELECT RELEASE_LOCK(?)'];
        $postgreSql = ["SELECT pg_try_advisory_lock(('x' || ?)::bit(64)::bigint)", "SELECT pg_advisory_unlock(('x' || ?)::bit(64)::bigint)"];

        yield 'MariaDB' => [Engine::MariaDB, Policy::create(), ...$mariaDb, 'rak200/migrations 273c291a9e80437e'];

        yield 'another project, on MariaDB' => [Engine::MariaDB, Policy::create()->history('blog'), ...$mariaDb, 'rak200/migrations 2151375c9e18dce7'];

        yield 'a history in a database of its own' => [Engine::MariaDB, Policy::create()->history(ownDatabase: true), ...$mariaDb, 'rak200/migrations 5a5b5101c2a91034'];

        yield 'PostgreSQL' => [Engine::PostgreSQL, Policy::create(), ...$postgreSql, '5be2076912c670fa'];

        yield 'another project, on PostgreSQL' => [Engine::PostgreSQL, Policy::create()->history('blog'), ...$postgreSql, '955a473129160004'];
    }

    public function testASecondRunIsToldWhoseTheFirstIs(): void
    {
        [$lock] = self::lock(Engine::MariaDB, ['SELECT GET_LOCK' => 0, self::MARIADB_HOLDER => [self::IDLE]]);

        $this->expectExceptionObject(new BusyException('Another run is going on in db-1/app, so nothing ran. It is of deployer from 10.0.0.5, in session 61.'));

        $lock->take();
    }

    public function testTheOtherRunCanEndMeanwhile(): void
    {
        [$lock] = self::lock(Engine::PostgreSQL, ['SELECT pg_try_advisory_lock' => false, self::PGSQL_HOLDER => []]);

        $this->expectExceptionObject(new BusyException('Another run is going on in 7412/app, so nothing ran. It has just ended.'));

        $lock->take();
    }

    public function testItSaysThatAnotherRunIsGoingOnAndTakesNothing(): void
    {
        [$lock, $pdo] = self::lock(Engine::MariaDB, [self::MARIADB_HOLDER => [self::IDLE]]);

        $this->assertSame('Another run is going on in db-1/app, so nothing ran. It is of deployer from 10.0.0.5, in session 61.', $lock->busy()->getMessage());
        $this->assertCount(1, self::ran($pdo));
    }

    public function testWithTheRuleOffThereIsNoLock(): void
    {
        $policy = Policy::create()->turnOffIn('ci', Rule::OneRun);
        [$lock, $pdo] = self::lock(Engine::MariaDB, [], $policy, 'ci');
        [$other] = self::lock(Engine::MariaDB, [], $policy, 'production');

        $lock->take();
        $lock->release();

        $this->assertSame([true, false, []], [$lock->isOff, $other->isOff, self::ran($pdo)]);
    }

    public function testTheLockOfASessionThatIsGoneIsFreeAlready(): void
    {
        [$lock, $pdo] = self::lock(Engine::MariaDB, ['SELECT RELEASE_LOCK' => FakePdo::error('HY000', 2006)]);

        $lock->release();

        $this->assertCount(1, self::ran($pdo));
    }

    public function testNoRunIsGoingOnWhenNoneHasTheLock(): void
    {
        [$lock, $pdo] = self::lock(Engine::MariaDB, [self::MARIADB_HOLDER => []]);

        $this->assertNull($lock->holder());
        $this->assertSame(['rak200/migrations 273c291a9e80437e'], self::ran($pdo)[0][1]);
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('runs')]
    public function testItSaysWhatTheServerShowsOfTheRun(Engine $engine, array $row, Run $run): void
    {
        [$lock] = self::lock($engine, [self::MARIADB_HOLDER => [$row], self::PGSQL_HOLDER => [$row]]);

        $this->assertEquals($run, $lock->holder());
    }

    /** @return iterable<string, array{Engine, array<string, mixed>, Run}> */
    public static function runs(): iterable
    {
        yield 'one that executes nothing' => [Engine::MariaDB, self::IDLE, new Run(61, 'deployer', '10.0.0.5', true, seconds: 0.012)];

        yield 'one that waits, on MariaDB' => [
            Engine::MariaDB,
            ['sql' => 'ALTER TABLE t ADD a INT', 'seconds' => '12.5000', 'waits' => 1] + self::IDLE,
            new Run(61, 'deployer', '10.0.0.5', true, 'ALTER TABLE t ADD a INT', '900', 12.5, true),
        ];

        yield 'one that runs, on PostgreSQL' => [
            Engine::PostgreSQL,
            ['session' => 140, 'user' => 'deployer', 'host' => null, 'shown' => true, 'sql' => 'ALTER TABLE t ADD a INT', 'statement' => '2026-12-26 14:18:40.878583+00', 'seconds' => '3.25', 'waits' => false],
            new Run(140, 'deployer', null, true, 'ALTER TABLE t ADD a INT', '2026-12-26 14:18:40.878583+00', 3.25),
        ];

        yield 'one of another user, on MariaDB' => [
            Engine::MariaDB,
            ['session' => 61, 'user' => null, 'host' => null, 'shown' => 0, 'sql' => null, 'statement' => null, 'seconds' => null, 'waits' => null],
            new Run(61),
        ];

        yield 'one with names that a terminal would obey' => [
            Engine::MariaDB,
            ['user' => "a\e[2J", 'host' => "b\e[2J:1"] + self::IDLE,
            new Run(61, 'a\u{1B}[2J', 'b\u{1B}[2J', true, seconds: 0.012),
        ];

        // What the runner executes for itself is not to be stopped, whether it waits or not.
        foreach (['UPDATE `app`.`migrations_history` SET state = ?', 'START TRANSACTION', 'commit', 'ROLLBACK', 'SHOW WARNINGS'] as $sql) {
            yield "{$sql}, on MariaDB" => [Engine::MariaDB, ['sql' => $sql, 'waits' => 1] + self::IDLE, new Run(61, 'deployer', '10.0.0.5', true, seconds: 0.012)];
        }

        foreach (['INSERT INTO "migrations"."history" ("module") VALUES ($1)', 'BEGIN', 'COMMIT'] as $sql) {
            yield "{$sql}, on PostgreSQL" => [Engine::PostgreSQL, ['sql' => $sql, 'waits' => true] + self::IDLE, new Run(61, 'deployer', '10.0.0.5', true, seconds: 0.012)];
        }

        foreach (['BEGIN NOT ATOMIC SELECT 1; END', 'ALTER TABLE t COMMENT = "COMMIT"'] as $sql) {
            yield "{$sql}, of a migration" => [Engine::MariaDB, ['sql' => $sql] + self::IDLE, new Run(61, 'deployer', '10.0.0.5', true, $sql, '900', 0.012)];
        }
    }

    /**
     * @param array<string, Answer> $answers
     *
     * @return array{RunLock, FakePdo}
     */
    private static function lock(Engine $engine, array $answers, ?Policy $policy = null, string $environment = 'production'): array
    {
        $policy = ($policy ?? Policy::create())->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $pdo = match ($engine) {
            Engine::MariaDB => new FakePdo('mysql', '12.3.4-MariaDB-ubu2404', $answers + ['SELECT CONCAT(@@hostname' => 'db-1/app']),
            Engine::PostgreSQL => new FakePdo('pgsql', '18.7', $answers + ['SELECT CONCAT(system_identifier' => '7412/app']),
        };

        return [new RunLock(new Database(new Connection($pdo, $environment), $policy), $policy), $pdo];
    }

    /** @return list<array{string, list<null|int|string>}> what ran after the connection was set */
    private static function ran(FakePdo $pdo): array
    {
        return array_slice($pdo->ran, $pdo->getAttribute(FakePdo::ATTR_DRIVER_NAME) === 'mysql' ? 4 : 3);
    }
}
