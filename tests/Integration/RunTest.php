<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use Closure;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Console;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\LockTimeout;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Retries;
use Rak200\Migrations\Rule;
use Rak200\Migrations\RunLock;
use Rak200\Migrations\RunWatch;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_values;
use function count;
use function fclose;
use function fgets;
use function getenv;
use function is_resource;
use function preg_replace;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function str_replace;
use function stream_get_contents;
use function usleep;

/**
 * One run at a time, the waits for a lock, and what stops them, with a runner in a process of its own.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers do; which statements they are asked is the unit suite's
#[Group('database')]
final class RunTest extends DatabaseTestCase
{
    /** The database that a test makes. */
    private const string DATABASE = 'migrations_runs';

    /** The user of the runs, who has every right on that database, and no other. */
    private const string USER = 'migrations_runner';

    /** Another user, with no right on it. */
    private const string OTHER = 'migrations_other';

    private const string ADD = 'ALTER TABLE plans ADD COLUMN name VARCHAR(20)';

    private const string AGAIN = "Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n";

    /** The engine of the test, once it made the database there. */
    private ?Engine $engine = null;

    /** @var list<resource> the processes that a test started */
    private array $processes = [];

    /** @var list<resource> what each of them reads, since one that waits for it would end if it were closed */
    private array $inputs = [];

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $index => $process) {
            proc_terminate($process, 9);
            fclose($this->inputs[$index]);
            proc_close($process);
        }

        $this->folder->remove();

        if ($this->engine !== null) {
            $administrator = $this->administrator($this->engine);

            // The test can still have connections, and a runner that was killed leaves its statement.
            if ($this->engine === Engine::MariaDB) {
                $administrator->exec('KILL USER ' . self::USER);
                $administrator->exec('KILL USER ' . self::OTHER);
            }

            $administrator->exec('DROP DATABASE IF EXISTS ' . self::DATABASE . ($this->engine === Engine::PostgreSQL ? ' WITH (FORCE)' : ''));
            $administrator->exec('DROP USER IF EXISTS ' . self::USER . ', ' . self::OTHER);
        }
    }

    #[DataProvider('engines')]
    public function testThereIsOneRunAtATime(Engine $engine): void
    {
        $this->make($engine);
        [$first, $database] = $this->lock($engine);
        [$second] = $this->lock($engine);
        [$other] = $this->lock($engine, policy: Policy::create()->history('other'));
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $elsewhere = new RunLock(new Database(new Connection($this->administrator($engine), 'test'), $policy), $policy);

        $first->take();
        $session = $second->holder()?->session;
        // Another project in the same database has a history of its own, and so has another database.
        $other->take();
        $this->assertNull($elsewhere->holder());
        $elsewhere->take();
        $elsewhere->release();
        // Neither of these frees it.
        $database->pdo->beginTransaction();
        $database->pdo->rollBack();
        $database->run(self::ADD);
        // And that one is over.
        $this->assertNull($second->holder()?->sql);

        try {
            $second->take();
            $this->fail('There were two.');
        } catch (BusyException $error) {
            $this->assertMatchesRegularExpression(
                '~^Another run is going on in \S+/migrations_runs, so nothing ran\. It is of migrations_runner( from [^:\s]+)?, in session \d+\.$~D',
                $error->getMessage()
            );
        }

        $first->release();
        $second->take();
        $this->assertNotSame($session, $first->holder()?->session);
        $second->release();
        $this->assertNull($first->holder());
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    #[DataProvider('engines')]
    public function testTheLockIsFreeAfterItsRunnerDies(Engine $engine): void
    {
        $this->make($engine);
        [$lock] = $this->lock($engine);
        [$runner] = $this->runner($engine);
        $this->assertNotNull($lock->holder());

        proc_terminate($runner, 9);

        $this->assertTrue(self::soon(static fn (): bool => $lock->holder() === null));
        $lock->take();
        $this->assertNotNull($lock->holder());
    }

    #[DataProvider('engines')]
    public function testAStatementThatGaveUpChangedNothingAndIsTriedAgain(Engine $engine): void
    {
        $this->make($engine);
        $report = $this->read($engine);
        $pauses = [];
        $columns = [];
        [$retries] = $this->retries($engine, function (int $seconds) use (&$pauses, &$columns, $report): void {
            $pauses[] = $seconds;
            $columns[] = $this->columns();
            count($pauses) < 2 || $report->commit();
        });

        $retries->statement(new PreparedStatement(self::ADD));

        $this->assertSame([[1, 2], [['id', 'price'], ['id', 'price']]], [$pauses, $columns]);
        $this->assertSame(['id', 'price', 'name'], $this->columns());
    }

    #[DataProvider('engines')]
    public function testAMigrationInATransactionIsAllTriedAgain(Engine $engine): void
    {
        $this->make($engine);
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();
        $other->exec('UPDATE plans SET price = 11 WHERE id = 1');
        $rows = [];
        [$retries, $database] = $this->retries($engine, function () use (&$rows, $other): void {
            $rows[] = $this->rows();
            $other->commit();
        });

        $retries->transaction(static function () use ($database): void {
            $database->execute(new PreparedStatement('INSERT INTO plans VALUES (?, ?)', [4, 40]));
            $database->execute(new PreparedStatement('UPDATE plans SET price = price + ?', [1]));
        });

        $this->assertSame([['1: 10', '2: 20', '3: 30']], $rows);
        $this->assertSame(['1: 12', '2: 21', '3: 31', '4: 41'], $this->rows());
    }

    #[DataProvider('engines')]
    public function testAMigrationThatADeadlockEndedIsTriedAgain(Engine $engine): void
    {
        $this->make($engine);
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();

        // Of the two, MariaDB ends the one that did less.
        for ($price = 0; $price < 20; ++$price) {
            $other->exec("UPDATE plans SET price = {$price} WHERE id > 1");
        }

        // It sleeps until the other session waits for its row. PostgreSQL ends the last one that waits, a second later.
        $sleep = $engine === Engine::MariaDB ? 'SLEEP(0.5)' : 'pg_sleep(1.8)';
        [, $out] = $this->runner($engine, <<<PHP
            \$set = static fn (int \$id, int \$price) => Rak200\\SqlBuilder\\Dml\\Update::create()->table('plans')->set('price', \$price)->where(Rak200\\SqlBuilder\\Common\\Expr::eq('id', \$id));

            yield \$set(1, 11);
            yield Rak200\\SqlBuilder\\Dml\\Select::create()->select(Rak200\\SqlBuilder\\Common\\Expr::raw('{$sleep}'));
            yield \$set(2, 22);
            PHP, '9s');
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(static fn (): bool => str_contains((string) $lock->holder()?->sql, $sleep)));

        $other->exec('UPDATE plans SET price = 0 WHERE id = 1');
        $other->commit();

        $this->assertSame(self::AGAIN . "It is done.\n", stream_get_contents($out));
        $this->assertSame(['1: 11', '2: 22', '3: 19'], $this->rows());
    }

    #[DataProvider('left')]
    public function testWhatCanHaveLeftSomethingIsNotTriedAgain(bool $inTransaction, string $sql, string $left): void
    {
        $this->make(Engine::MariaDB);
        $other = $this->connect(Engine::MariaDB, self::DATABASE, self::USER);
        $other->exec('CREATE TABLE copies (id INT, price INT) ENGINE = Aria');
        $other->exec('CREATE PROCEDURE copy_twice() BEGIN INSERT INTO plans VALUES (4, 40); COMMIT; UPDATE plans SET price = 0 WHERE id = 3; END');
        $other->beginTransaction();
        $other->exec('UPDATE plans SET price = 31 WHERE id = 3');
        $pauses = 0;
        [$retries, $database] = $this->retries(Engine::MariaDB, static function () use (&$pauses): void {
            ++$pauses;
        });
        $statement = new PreparedStatement($sql);

        try {
            $inTransaction
                ? $retries->transaction(static function () use ($database, $statement): void {
                    $database->execute($statement);
                })
                : $retries->statement($statement);
            $this->fail('It ran.');
        } catch (PDOException $error) {
            $this->assertSame([1205, 0], [$error->errorInfo[1] ?? null, $pauses]);
        }

        $other->commit();
        $this->assertSame([$left], self::values($other, "SELECT CONCAT((SELECT COUNT(*) FROM copies), ' ', (SELECT COUNT(*) FROM plans))"));
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function left(): iterable
    {
        yield 'rows in a table with no transactions' => [false, 'INSERT INTO copies SELECT * FROM plans', '2 3'];

        yield 'the same, in a transaction' => [true, 'INSERT INTO copies SELECT * FROM plans', '2 3'];

        yield 'what a procedure committed' => [false, 'CALL copy_twice()', '0 4'];
    }

    #[DataProvider('statements')]
    public function testCancelStopsAStatementAndTheRunnerRecordsIt(Engine $engine, string $sql, bool $waits): void
    {
        $this->make($engine);
        $report = $waits ? $this->read($engine) : null;
        [, $out] = $this->runner($engine, "yield new RawSql('{$sql}', '{$sql}');");
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(static fn (): bool => $lock->holder()?->sql === $sql && $lock->holder()?->waits === $waits));

        [$code, $said, $err] = $this->type($engine, 'cancel');

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertSame("Stopping after N s: {$sql}\nThe run ended.\n", $said);
        $this->assertSame("It failed.\n", stream_get_contents($out));
        $this->assertSame(['failed', match ($engine) {
            Engine::MariaDB => '1317',
            Engine::PostgreSQL => '57014',
        }], self::values($this->administrator($engine, self::DATABASE), 'SELECT state FROM ' . self::history($engine) . ' UNION ALL SELECT error_code FROM ' . self::history($engine)));
        $this->assertNull($lock->holder());
        // Nothing is left that would change the table now.
        $report?->commit();
        $this->assertSame([['id', 'price'], ['1: 10', '2: 20', '3: 30']], [$this->columns(), $this->rows()]);
    }

    /** @return iterable<string, array{Engine, string, bool}> */
    public static function statements(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield "one that waits, on {$engine->name}" => [$engine, self::ADD, true];
        }

        yield 'one that runs, on MariaDB' => [Engine::MariaDB, 'UPDATE plans SET price = SLEEP(9)', false];

        yield 'one that runs, on PostgreSQL' => [Engine::PostgreSQL, 'ALTER TABLE plans ALTER price TYPE TEXT USING CONCAT(pg_sleep(9), price)', false];
    }

    #[DataProvider('engines')]
    public function testWhatTheRunnerWritesForItselfIsNoStatementOfAMigration(Engine $engine): void
    {
        $this->make($engine);
        [$lock] = $this->lock($engine);
        [$first] = $this->runner($engine);
        proc_terminate($first, 9);
        $this->assertTrue(self::soon(static fn (): bool => $lock->holder() === null));
        // The first one made the history, and now no row can be added to it.
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();
        $other->exec(match ($engine) {
            Engine::MariaDB => 'UPDATE migrations_history SET batch = 1',
            Engine::PostgreSQL => 'LOCK TABLE migrations.history IN SHARE MODE',
        });

        [, $out] = $this->runner($engine, "yield new RawSql('" . self::ADD . "', '" . self::ADD . "');");
        $this->assertTrue(self::soon(fn (): bool => $this->waiting() === 1));
        $run = $lock->holder();

        $this->assertSame([true, null, false], [$run?->isShown, $run?->sql, $run?->waits]);
        $other->rollBack();
        $this->assertSame("It is done.\n", stream_get_contents($out));
    }

    #[DataProvider('engines')]
    public function testCancelStopsTheStatementOfARunnerThatDied(Engine $engine): void
    {
        $this->make($engine);
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();
        $other->exec('UPDATE plans SET price = 0 WHERE id = 1');
        $sql = 'UPDATE plans SET price = 5 WHERE id = 1';
        [$runner] = $this->runner($engine, "yield new RawSql('{$sql}', '{$sql}');");
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(fn (): bool => $lock->holder()?->sql === $sql && $this->waiting() === 1));
        proc_terminate($runner, 9);
        // A wait for a table would end here on MariaDB, which looks for its client once a second.
        usleep(1_200_000);
        $this->assertSame($sql, $lock->holder()?->sql, 'The server goes on with it.');

        [$code, $said] = $this->type($engine, 'cancel');

        $this->assertSame([ExitCode::Done, "Stopping after N s: {$sql}\nThe run ended.\n"], [$code, $said]);
        $other->commit();
        $this->assertSame(['1: 0', '2: 20', '3: 30'], $this->rows());
    }

    #[DataProvider('engines')]
    public function testAnotherUserCannotStopIt(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $report = $this->read($engine);
        [, $out] = $this->runner($engine, "yield new RawSql('" . self::ADD . "', '" . self::ADD . "');");
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(static fn (): bool => $lock->holder()?->waits === true));

        [$code, $said, $err] = $this->type($engine, 'cancel', self::OTHER);

        $this->assertSame([ExitCode::Failed, ''], [$code, $said]);
        $this->assertMatchesRegularExpression('~^The run is of (another user of the server|migrations_runner), in session \d+, and only its own user can stop it, or an administrator of the server\.\n$~D', $err);

        // It can now see what every session executes, and not stop it.
        $administrator->exec(match ($engine) {
            Engine::MariaDB => 'GRANT PROCESS ON *.* TO ' . self::OTHER,
            Engine::PostgreSQL => 'GRANT pg_read_all_stats TO ' . self::OTHER,
        });
        [$code, $said, $err] = $this->type($engine, 'cancel', self::OTHER);

        $this->assertSame([ExitCode::Failed, ''], [$code, $said]);
        $this->assertStringStartsWith('The server did not stop the run, which is of migrations_runner', $err);
        $report->commit();
        $this->assertSame("It is done.\n", stream_get_contents($out));
    }

    #[DataProvider('waits')]
    public function testWatchSaysWhatARunWaitsFor(Engine $engine, bool $mayAsk, string $migration, string $line): void
    {
        $administrator = $this->make($engine);
        $mayAsk && $administrator->exec('GRANT PROCESS ON *.* TO ' . self::USER);
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();
        $other->exec('UPDATE plans SET price = 0 WHERE id = 1');
        $this->runner($engine, $migration);
        [$lock, $database] = $this->lock($engine);
        $this->assertTrue(self::soon(static fn (): bool => $lock->holder()?->sql !== null));
        $later = $this->read($engine, 'notes');
        // One more that wants the table, or its first row.
        $this->start([PHP_BINARY, '-r', 'new PDO($argv[1], $argv[2], (string) getenv("TEST_DATABASE_PASSWORD"))->exec($argv[3]);', '--', $this->dsn($engine, self::DATABASE), self::USER, 'UPDATE plans SET price = 5 WHERE id = 1']);
        $this->assertTrue(self::soon(fn (): bool => $this->waiting() === 2));
        $said = '';

        new RunWatch($database, $lock, static function (string $text) use (&$said): void {
            $said .= $text;
        }, static function () use (&$said, $other): void {
            // Until it says something of the statement.
            str_contains($said, ' s: ') && $other->inTransaction() ? $other->commit() : usleep(200_000);
        })->follow();

        $this->assertMatchesRegularExpression(
            '~^The run is of migrations_runner( from \S+)?, in session \d+\.\n\n(ALTER|UPDATE) .+\n  \d s: '
            . str_replace(['OTHER', 'LATER'], [self::session($engine, $other), self::session($engine, $later)], $line)
            . '\n\nThe run ended\.\n$~D',
            $said
        );
    }

    /** @return iterable<string, array{Engine, bool, string, string}> */
    public static function waits(): iterable
    {
        $add = "yield new RawSql('" . self::ADD . "', '" . self::ADD . "');";
        $update = "yield Rak200\\SqlBuilder\\Dml\\Update::create()->table('plans')->set('price', 1)->where(Rak200\\SqlBuilder\\Common\\Expr::eq('id', 1));";

        yield 'a table, on MariaDB' => [Engine::MariaDB, true, $add, 'waiting for a lock\. Sessions with a transaction open, the oldest first: OTHER, LATER\. Sessions that wait behind it: 1\.'];

        yield 'a table, with no privilege to ask' => [Engine::MariaDB, false, $add, 'waiting for a lock\.'];

        yield 'a row, on MariaDB' => [Engine::MariaDB, true, $update, 'waiting for a lock\. Sessions that block it: OTHER\. Sessions that wait behind it: 1\.'];

        yield 'a row, with no privilege to ask' => [Engine::MariaDB, false, $update, 'running\.'];

        yield 'a table, on PostgreSQL' => [Engine::PostgreSQL, false, $add, 'waiting for a lock\. Sessions that block it: OTHER\. Sessions that wait behind it: 1\.'];

        yield 'a row, on PostgreSQL' => [Engine::PostgreSQL, false, $update, 'waiting for a lock\. Sessions that block it: OTHER\. Sessions that wait behind it: 1\.'];
    }

    /** Makes the database, with a table in it, and gives a connection that can make users. */
    private function make(Engine $engine): PDO
    {
        $administrator = $this->administrator($engine);
        $password = $administrator->quote((string) getenv('TEST_DATABASE_PASSWORD'));
        $this->engine = $engine;

        foreach ([self::USER, self::OTHER] as $user) {
            $administrator->exec("CREATE USER {$user} " . ($engine === Engine::MariaDB ? 'IDENTIFIED BY ' : 'PASSWORD ') . $password);
        }

        if ($engine === Engine::MariaDB) {
            $administrator->exec('CREATE DATABASE ' . self::DATABASE);
            $administrator->exec('GRANT ALL ON ' . self::DATABASE . '.* TO ' . self::USER);
            $administrator->exec('GRANT SELECT ON ' . self::DATABASE . '.* TO ' . self::OTHER);
        } else {
            $administrator->exec('CREATE DATABASE ' . self::DATABASE . ' OWNER ' . self::USER);
        }

        $owner = $this->connect($engine, self::DATABASE, self::USER);
        $owner->exec('CREATE TABLE plans (id INT PRIMARY KEY, price INT)');
        $owner->exec('INSERT INTO plans VALUES (1, 10), (2, 20), (3, 30)');
        $owner->exec('CREATE TABLE notes (id INT)');

        return $administrator;
    }

    /** A session that read a table, and keeps its transaction open, as a long report does. */
    private function read(Engine $engine, string $table = 'plans'): PDO
    {
        $pdo = $this->connect($engine, self::DATABASE, self::USER);
        $pdo->beginTransaction();
        self::values($pdo, "SELECT id FROM {$table}");

        return $pdo;
    }

    /** How many sessions of the server wait for a lock. */
    private function waiting(): int
    {
        self::assertNotNull($this->engine);

        // MariaDB's list of transactions stays as it was while it is read more than ten times a second.
        $count = self::values($this->administrator($this->engine), match ($this->engine) {
            Engine::MariaDB => "SELECT COUNT(*) + (SELECT CAST(variable_value AS SIGNED) FROM information_schema.global_status WHERE variable_name = 'INNODB_ROW_LOCK_CURRENT_WAITS') FROM information_schema.processlist WHERE state LIKE 'Waiting for%lock'",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        })[0];
        self::assertIsInt($count);

        return $count;
    }

    /** The number of a session on its server. */
    private static function session(Engine $engine, PDO $pdo): string
    {
        $number = self::values($pdo, $engine === Engine::MariaDB ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()')[0];
        self::assertIsInt($number);

        return "{$number}";
    }

    /** @return array{RunLock, Database} the lock of a run, on a connection of its own */
    private function lock(Engine $engine, string $limit = '1s', ?Policy $policy = null): array
    {
        $policy = ($policy ?? Policy::create())->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($this->connect($engine, self::DATABASE, self::USER), 'test'), $policy, new LockTimeout($limit));

        return [new RunLock($database, $policy), $database];
    }

    /**
     * @param Closure(int): void $pause what happens in the place of each pause
     *
     * @return array{Retries, Database}
     */
    private function retries(Engine $engine, Closure $pause): array
    {
        [, $database] = $this->lock($engine);

        return [new Retries($database, static function (): void {}, $pause), $database];
    }

    /**
     * Starts a runner, and gives it back when it has the lock.
     *
     * @param null|string $migration the body of the `up()` that it applies
     *
     * @return array{resource, resource} the process, and what it prints from then on
     */
    private function runner(Engine $engine, ?string $migration = null, string $limit = 'none'): array
    {
        [$process, $out] = $this->start([
            PHP_BINARY,
            __DIR__ . '/../Fixtures/runner.php',
            $this->dsn($engine, self::DATABASE),
            self::USER,
            $limit,
            ...($migration === null ? [] : [$this->folder->migration($migration)->path]),
        ]);

        $first = fgets($out);

        // What it says instead is an error, and then it ends.
        $this->assertSame("It has the lock.\n", $first === "It has the lock.\n" ? $first : $first . stream_get_contents($out));

        return [$process, $out];
    }

    /**
     * Starts a process that ends with the test.
     *
     * @param list<string> $command
     *
     * @return array{resource, resource} the process, and what it prints
     */
    private function start(array $command): array
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w']], $pipes);

        $this->assertIsResource($process);
        $this->assertTrue(is_resource($pipes[0]) && is_resource($pipes[1]));
        $this->processes[] = $process;
        $this->inputs[] = $pipes[0];

        return [$process, $pipes[1]];
    }

    /** @return array{ExitCode, string, string} how the command ended, and what went to each output, with `N` for a time */
    private function type(Engine $engine, string $verb, string $user = self::USER): array
    {
        $dsn = $this->dsn($engine, self::DATABASE);
        $out = '';
        $err = '';
        $path = $this->folder->write('migrations.php', <<<PHP
            <?php

            use Rak200\\Migrations\\Connection;
            use Rak200\\Migrations\\Policy;
            use Rak200\\Migrations\\Rule;

            return Policy::create()
                ->targets('12.3', '18')
                ->folders('migrations')
                ->turnOff(Rule::RightDatabase)
                ->connect('default', static fn () => new Connection(new PDO('{$dsn}', '{$user}', (string) getenv('TEST_DATABASE_PASSWORD')), 'test'));
            PHP);

        $code = new Console(
            static function (string $text) use (&$out): void {
                $out .= $text;
            },
            static function (string $text) use (&$err): void {
                $err .= $text;
            }
        )->run(['bin/migrations', $verb, "--config={$path}"]);

        return [$code, (string) preg_replace('~ \d+ s: ~', ' N s: ', $out), $err];
    }

    /** @return list<mixed> the columns of the table, as another session sees them */
    private function columns(): array
    {
        self::assertNotNull($this->engine);

        return self::values($this->administrator($this->engine, self::DATABASE), "SELECT column_name FROM information_schema.columns WHERE table_name = 'plans' ORDER BY ordinal_position");
    }

    /** @return list<mixed> its rows */
    private function rows(): array
    {
        self::assertNotNull($this->engine);

        return self::values($this->administrator($this->engine, self::DATABASE), "SELECT CONCAT(id, ': ', price) FROM plans ORDER BY id");
    }

    private static function history(Engine $engine): string
    {
        return match ($engine) {
            Engine::MariaDB => 'migrations_history',
            Engine::PostgreSQL => 'migrations.history',
        };
    }

    /** @return list<mixed> the one column of a query */
    private static function values(PDO $pdo, string $sql): array
    {
        $rows = $pdo->query($sql);

        self::assertNotFalse($rows);

        return array_values($rows->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Whether something is so within 5 s.
     *
     * @param Closure(): bool $is
     */
    private static function soon(Closure $is): bool
    {
        for ($i = 0; $i < 250; ++$i) {
            if ($is()) {
                return true;
            }

            usleep(20_000);
        }

        return false;
    }
}
