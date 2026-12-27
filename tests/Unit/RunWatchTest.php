<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\Migrations\RunLock;
use Rak200\Migrations\RunWatch;
use Rak200\Migrations\Tests\Fixtures\FakePdo;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function str_contains;

/**
 * What it says of what the servers answer. What they answer is for the database group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(RunWatch::class)]
final class RunWatchTest extends TestCase
{
    private const string ADD = 'ALTER TABLE t ADD a INT';

    /** The error of a user who may not ask who waits for whom. */
    private const int NOT_ALLOWED = 1227;

    /** @var list<int> */
    private array $pauses = [];

    public function testWithNoRunThereIsNothingToFollow(): void
    {
        $this->assertSame("No run is going on in db-1/app.\n", $this->follow(Engine::MariaDB, []));
        $this->assertSame([], $this->pauses);
    }

    public function testItSaysMoreSeldomAsAStatementTakesLonger(): void
    {
        $said = $this->follow(Engine::PostgreSQL, [
            self::look(0.0),
            self::look(0.9),
            self::look(1.0),
            self::look(1.9),
            self::look(2.0),
            self::look(3.9),
            self::look(50.0),
            self::look(99.9),
            self::look(100.0),
            self::look(159.9),
            self::look(160.0),
            self::look(219.9),
        ], ['blockers' => null, 'transactions' => null, 'behind' => 0]);

        $this->assertSame(<<<'TEXT'
            The run is of deployer, in session 61.

            ALTER TABLE t ADD a INT
              1 s: running. Sessions that wait behind it: 0.
              2 s: running. Sessions that wait behind it: 0.
              50 s: running. Sessions that wait behind it: 0.
              100 s: running. Sessions that wait behind it: 0.
              2 min: running. Sessions that wait behind it: 0.

            The run ended.

            TEXT, $said);
        $this->assertSame([12, [500000]], [count($this->pauses), array_unique($this->pauses)]);
    }

    public function testEachStatementStartsAnew(): void
    {
        $said = $this->follow(Engine::PostgreSQL, [
            self::look(30.0),
            self::look(31.0, 'UPDATE t SET a = 1', 'the second'),
            self::look(31.5, 'UPDATE t SET a = 1', 'the second'),
            self::look(0.5, 'UPDATE t SET a = 1', 'the third'),
            self::look(99.0, null, null),
            self::look(1.0, 'UPDATE t SET a = 1', 'the third'),
        ], ['blockers' => null, 'transactions' => null, 'behind' => 2]);

        $this->assertSame(<<<'TEXT'
            The run is of deployer, in session 61.

            ALTER TABLE t ADD a INT
              30 s: running. Sessions that wait behind it: 2.

            UPDATE t SET a = 1
              31 s: running. Sessions that wait behind it: 2.

            UPDATE t SET a = 1
              1 s: running. Sessions that wait behind it: 2.

            The run ended.

            TEXT, $said);
    }

    public function testItEndsWithTheRunThatItFound(): void
    {
        $said = $this->follow(Engine::PostgreSQL, [self::look(0.0), ['session' => 62] + self::look(9.0)]);

        $this->assertSame("The run is of deployer, in session 61.\n\nThe run ended.\n", $said);
        $this->assertCount(1, $this->pauses);
    }

    public function testItSaysWhenItCannotSee(): void
    {
        $said = $this->follow(Engine::MariaDB, [['user' => null, 'shown' => 0] + self::look(9.0, null, null)]);

        $this->assertSame("The run is of another user of the server, in session 61.\nThe server does not show this user what it executes.\n\nThe run ended.\n", $said);
    }

    /** @param null|array<string, mixed>|PDOException $queue */
    #[DataProvider('queues')]
    public function testItSaysWhoIsBeforeAndBehind(Engine $engine, bool $waits, array|PDOException|null $queue, string $line): void
    {
        $said = $this->follow($engine, [['waits' => $waits] + self::look(3.0)], $queue);

        $this->assertStringContainsString("\nALTER TABLE t ADD a INT\n  3 s: {$line}\n\n", $said);
    }

    /** @return iterable<string, array{Engine, bool, null|array<string, mixed>|PDOException, string}> */
    public static function queues(): iterable
    {
        yield 'for a table, on PostgreSQL' => [
            Engine::PostgreSQL,
            true,
            ['blockers' => '138', 'transactions' => null, 'behind' => 4],
            'waiting for a lock. Sessions that block it: 138. Sessions that wait behind it: 4.',
        ];

        yield 'for a table, on MariaDB' => [
            Engine::MariaDB,
            true,
            ['blockers' => null, 'transactions' => '12,7,9', 'behind' => 4],
            'waiting for a lock. Sessions with a transaction open, the oldest first: 12, 7, 9. Sessions that wait behind it: 4.',
        ];

        yield 'for a table with nobody in sight' => [
            Engine::MariaDB,
            true,
            ['blockers' => null, 'transactions' => null, 'behind' => 0],
            'waiting for a lock. Sessions that wait behind it: 0.',
        ];

        // The state of the session does not say that it waits for a row.
        yield 'for a row, on MariaDB' => [
            Engine::MariaDB,
            false,
            ['blockers' => '7,9,12,15,20', 'transactions' => '7,9,12,15,20', 'behind' => 0],
            'waiting for a lock. Sessions that block it: 7, 9, 12 and 2 more. Sessions that wait behind it: 0.',
        ];

        yield 'for nothing' => [
            Engine::MariaDB,
            false,
            ['blockers' => null, 'transactions' => '7,9', 'behind' => 1],
            'running. Sessions that wait behind it: 1.',
        ];

        yield 'with no privilege to ask' => [Engine::MariaDB, true, FakePdo::error('42000', self::NOT_ALLOWED), 'waiting for a lock.'];

        yield 'once it is over' => [Engine::MariaDB, true, null, 'waiting for a lock.'];
    }

    public function testItAsksOfTheSessionOfTheRun(): void
    {
        $asked = [];

        foreach (Engine::cases() as $engine) {
            $this->follow($engine, [self::look(3.0)], null, $pdo);
            $asked[] = array_map(static fn (array $ran): array => $ran[1], array_values(array_filter($pdo->ran, static fn (array $ran): bool => str_contains($ran[0], ' AS behind'))));
        }

        $this->assertSame([[[61]], [[61]]], $asked);
    }

    public function testAnotherErrorIsOne(): void
    {
        $error = FakePdo::error('HY000', 2006);
        $this->expectExceptionObject($error);

        $this->follow(Engine::MariaDB, [self::look(3.0)], $error);
    }

    /** @return array<string, mixed> a run as the server shows it */
    private static function look(float $seconds, ?string $sql = self::ADD, ?string $statement = 'the first'): array
    {
        return ['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => $sql, 'statement' => $statement, 'seconds' => (string) $seconds, 'waits' => 0];
    }

    /**
     * What it says of a run.
     *
     * @param list<array<string, mixed>>             $looks the run at each look, until it ends
     * @param null|array<string, mixed>|PDOException $queue
     *
     * @param-out FakePdo $pdo
     */
    private function follow(Engine $engine, array $looks, array|PDOException|null $queue = null, ?FakePdo &$pdo = null): string
    {
        $holder = FakePdo::series(...[...array_map(static fn (array $run): array => [$run], $looks), []]);
        $answer = $queue instanceof PDOException ? $queue : array_values(array_filter([$queue]));
        $pdo = match ($engine) {
            Engine::MariaDB => new FakePdo('mysql', '12.3.4-MariaDB-ubu2404', ['SELECT CONCAT' => 'db-1/app', 'SELECT l.' => $holder, "SELECT\n" => $answer]),
            Engine::PostgreSQL => new FakePdo('pgsql', '18.7', ['SELECT CONCAT' => '7412/app', 'SELECT l.' => $holder, "SELECT\n" => $answer]),
        };
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($pdo, 'production'), $policy);
        $said = '';

        new RunWatch($database, new RunLock($database, $policy), static function (string $text) use (&$said): void {
            $said .= $text;
        }, function (int $microseconds): void {
            $this->pauses[] = $microseconds;
        })->follow();

        return $said;
    }
}
