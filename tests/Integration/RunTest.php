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
use Rak200\Migrations\Tests\Fixtures\RunningCommand;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_map;
use function count;
use function str_contains;
use function str_replace;
use function usleep;

/**
 * One run at a time, the waits for a lock, and what stops them, with a runner in a process of its own.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers do; which statements they are asked is the unit suite's
#[Group('database')]
final class RunTest extends CommandTestCase
{
    private const string ADD = 'ALTER TABLE plans ADD COLUMN name VARCHAR(20)';

    /** The step of a migration that does it. */
    private const string RAW = "yield new RawSql('" . self::ADD . "', '" . self::ADD . "');";

    private const string AGAIN = "  Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n";

    /** What a run says when it applied its one migration. */
    private const string DONE = "  Applied in N s.\n\nApplied: 1.\n";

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
                '~^Another run is going on in \S+/migrations_app, so nothing ran\. It is of migrations_user( from [^:\s]+)?, in session \d+\.$~D',
                $error->getMessage()
            );
        }

        $first->release();
        $second->take();
        $this->assertNotSame($session, $first->holder()?->session);
        $second->release();
        $this->assertNull($first->holder());
    }

    #[DataProvider('engines')]
    public function testTheLockIsFreeAfterItsRunnerDies(Engine $engine): void
    {
        $this->make($engine);
        $report = $this->read($engine);
        $runner = $this->begin(self::RAW, '1s');
        [$lock] = $this->lock($engine);
        // Between two tries, when the server has nothing to do for it.
        $this->assertSame(self::AGAIN, $runner->line());
        $this->assertSame([true, null], [$lock->holder()?->isShown, $lock->holder()?->sql]);

        $runner->kill();

        $this->assertTrue(self::soon(static fn (): bool => $lock->holder() === null));
        $lock->take();
        $this->assertNotNull($lock->holder());
        $report->commit();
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
        $runner = $this->begin(<<<PHP
            \$set = static fn (int \$id, int \$price) => Update::create()->table('plans')->set('price', \$price)->where(Expr::eq('id', \$id));

            yield \$set(1, 11);
            yield Select::create()->select(Expr::raw('{$sleep}'));
            yield \$set(2, 22);
            PHP, '9s');
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(static fn (): bool => str_contains((string) $lock->holder()?->sql, $sleep)));

        $other->exec('UPDATE plans SET price = 0 WHERE id = 1');
        $other->commit();

        $this->assertSame([0, self::AGAIN . self::DONE, ''], $this->end($runner));
        $this->assertSame(['1: 11', '2: 22', '3: 19'], $this->rows());
    }

    #[DataProvider('left')]
    public function testWhatCanHaveLeftSomethingIsNotTriedAgain(bool $inTransaction, string $storage, string $sql, string $left): void
    {
        $this->make(Engine::MariaDB);
        $other = $this->connect(Engine::MariaDB, self::DATABASE, self::USER);
        $other->exec("CREATE TABLE copies (id INT, price INT) ENGINE = {$storage}");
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

        // The runner asks it again, for the history.
        $this->assertSame([false, $sql === 'CALL copy_twice()'], [$retries->leftNothing($statement), !$retries->hasLeftRows()]);
        $other->commit();
        $this->assertSame([$left], self::values($other, "SELECT CONCAT((SELECT COUNT(*) FROM copies), ' ', (SELECT COUNT(*) FROM plans))"));
    }

    /** @return iterable<string, array{bool, string, string, string}> */
    public static function left(): iterable
    {
        foreach (['Aria', 'MyISAM', 'MEMORY'] as $storage) {
            yield "rows in {$storage}" => [false, $storage, 'INSERT INTO copies SELECT * FROM plans', '2 3'];

            yield "the same, in a transaction, in {$storage}" => [true, $storage, 'INSERT INTO copies SELECT * FROM plans', '2 3'];
        }

        yield 'what a procedure committed' => [false, 'InnoDB', 'CALL copy_twice()', '0 4'];
    }

    /** The server keeps 64 warnings of a statement, and the one that says that rows stay comes last. */
    public function testRowsThatStayAreSeenBehindManyWarnings(): void
    {
        $this->make(Engine::MariaDB);
        $other = $this->connect(Engine::MariaDB, self::DATABASE, self::USER);
        $other->exec('CREATE TABLE copies (price DECIMAL(3, 1)) ENGINE = Aria');
        $other->exec('INSERT INTO plans SELECT seq, seq FROM seq_4_to_100');
        $other->beginTransaction();
        $other->exec('UPDATE plans SET price = 0 WHERE id = 100');
        $pauses = 0;
        [$retries] = $this->retries(Engine::MariaDB, static function () use (&$pauses): void {
            ++$pauses;
        });

        try {
            // Each price is cut, with a warning.
            $retries->statement($statement = new PreparedStatement('INSERT INTO copies SELECT 1.23 FROM plans'));
            $this->fail('It ran.');
        } catch (PDOException $error) {
            $this->assertSame([1205, 0], [$error->errorInfo[1] ?? null, $pauses]);
        }

        $this->assertFalse($retries->leftNothing($statement));
        $other->commit();
        $this->assertSame([99], self::values($other, 'SELECT COUNT(*) FROM copies'));
    }

    /**
     * Of two sessions that wait for each other, MariaDB ends the one that did less. Both wrote what it cannot undo.
     *
     * @param string $last what waits for a row of the other session, the second one
     * @param int    $rows how many rows stay of both
     */
    #[DataProvider('deadlocks')]
    public function testRowsThatStayAfterADeadlockAreNotWrittenTwice(string $last, int $rows): void
    {
        $this->make(Engine::MariaDB);
        $this->connect(Engine::MariaDB, self::DATABASE, self::USER)->exec('CREATE TABLE copies (price DECIMAL(3, 1)) ENGINE = Aria');
        $pauses = 0;
        [$retries, $database] = $this->retries(Engine::MariaDB, static function () use (&$pauses): void {
            ++$pauses;
        }, '9s');
        $other = $this->start([PHP_BINARY, '-r', <<<'PHP'
            $pdo = new PDO($argv[1], $argv[2], (string) getenv('TEST_DATABASE_PASSWORD'));
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO copies VALUES (9)');

            for ($price = 0; $price < 20; ++$price) {
                $pdo->exec("UPDATE plans SET price = {$price} WHERE id > 1");
            }

            echo "ready\n";

            do {
                usleep(20_000);
                $waits = $pdo->query("SELECT variable_value FROM information_schema.global_status WHERE variable_name = 'INNODB_ROW_LOCK_CURRENT_WAITS'")->fetchColumn();
            } while ($waits === '0');

            $pdo->exec('UPDATE plans SET price = 0 WHERE id = 1');
            $pdo->commit();
            PHP, '--', $this->dsn(Engine::MariaDB, self::DATABASE), self::USER]);
        $this->assertSame("ready\n", $other->line());

        try {
            $retries->transaction(static function () use ($database, $last): void {
                foreach (['INSERT INTO copies VALUES (1)', 'UPDATE plans SET price = 11 WHERE id = 1', $last] as $sql) {
                    $database->execute(new PreparedStatement($sql));
                }
            });
            $this->fail('It ran.');
        } catch (PDOException $error) {
            $this->assertSame([1213, 0, true], [$error->errorInfo[1] ?? null, $pauses, $retries->hasLeftRows()]);
        }

        $this->assertSame([0, '', ''], $other->end());
        $this->assertSame([[$rows], ['1: 0', '2: 19', '3: 19']], [self::values($this->administrator(Engine::MariaDB, self::DATABASE), 'SELECT COUNT(*) FROM copies'), $this->rows()]);
    }

    /** @return iterable<string, array{string, int}> */
    public static function deadlocks(): iterable
    {
        yield 'with nothing else to warn of' => ['UPDATE plans SET price = 22 WHERE id = 2', 2];

        yield 'with more warnings than the server keeps' => ['INSERT INTO copies SELECT IFNULL(p.price, 1.23) FROM seq_1_to_99 s LEFT JOIN plans p ON p.id = CAST(s.seq AS SIGNED) - 97', 100];
    }

    /**
     * @param list<string> $whole statements that fail after they changed something, and are taken for undone
     * @param list<string> $parts others, which leave a part
     * @param list<string> $back  what brings that back
     */
    #[DataProvider('failures')]
    public function testWhatAStatementLeavesWhenItFailsByItself(Engine $engine, array $whole, array $parts, array $back): void
    {
        $this->make($engine);
        $administrator = $this->administrator($engine, self::DATABASE);
        [$retries] = $this->retries($engine, static function (): void {}, on: $administrator);
        $fail = static function (string $sql) use ($retries): bool {
            try {
                $retries->statement($statement = new PreparedStatement($sql));
            } catch (PDOException) {
                return $retries->leftNothing($statement);
            }

            self::fail("It ran: {$sql}");
        };

        foreach ($back as $sql) {
            $administrator->exec($sql);
        }

        $before = $this->everything();

        foreach ($whole as $sql) {
            $this->assertSame([true, $before], [$fail($sql), $this->everything()], $sql);
        }

        foreach ($parts as $sql) {
            $this->assertFalse($fail($sql), $sql);
            $this->assertNotSame($before, $this->everything(), $sql);

            foreach ($back as $make) {
                $administrator->exec($make);
            }
        }
    }

    /** @return iterable<string, array{Engine, list<string>, list<string>, list<string>}> */
    public static function failures(): iterable
    {
        yield 'MariaDB' => [
            Engine::MariaDB,
            [
                'ALTER TABLE plans ADD COLUMN name INT, ADD COLUMN price INT',
                'ALTER TABLE plans ADD COLUMN name INT, ADD UNIQUE KEY once (half)',
                'ALTER TABLE plans DROP COLUMN half, ADD CONSTRAINT few CHECK (id < 2), ALGORITHM = COPY',
                'CREATE OR REPLACE UNIQUE INDEX halves ON plans (half)',
                'CREATE OR REPLACE VIEW seen AS SELECT missing FROM plans',
                'CREATE TABLE made (id INT PRIMARY KEY) SELECT 1 AS id UNION ALL SELECT 1',
                'CREATE TABLE made (id INT PRIMARY KEY) ENGINE = Aria SELECT 1 AS id UNION ALL SELECT 1',
                'GRANT SELECT (id), INSERT (missing) ON plans TO ' . self::OTHER,
                'INSERT INTO plans (id) VALUES (4), (1)',
                'RENAME TABLE doomed TO made, plans TO notes',
                "SET GLOBAL max_statement_time = 7, GLOBAL innodb_print_all_deadlocks = 'maybe'",
                'UPDATE plans SET id = 5',
            ],
            [
                'CREATE OR REPLACE TABLE doomed (id INT PRIMARY KEY) SELECT 1 AS id UNION ALL SELECT 1',
                'DROP SEQUENCE counted, missing',
                'DROP TABLE doomed, missing',
                'DROP VIEW seen, missing',
                'GRANT INSERT ON plans TO ' . self::OTHER . ', nobody_at_all',
                'INSERT INTO kept VALUES (2), (1)',
            ],
            [
                'CREATE TABLE IF NOT EXISTS doomed (id INT)',
                'CREATE SEQUENCE IF NOT EXISTS counted',
                'ALTER TABLE plans ADD COLUMN IF NOT EXISTS half INT DEFAULT 1, ADD KEY IF NOT EXISTS halves (half)',
                'CREATE OR REPLACE VIEW seen AS SELECT id FROM plans',
                'CREATE OR REPLACE TABLE kept (id INT PRIMARY KEY) ENGINE = Aria SELECT 1 AS id',
                'GRANT INSERT ON plans TO ' . self::OTHER . '; REVOKE INSERT ON plans FROM ' . self::OTHER,
            ],
        ];

        yield 'PostgreSQL' => [
            Engine::PostgreSQL,
            [
                'ALTER TABLE plans ADD COLUMN name INT, ADD COLUMN price INT',
                'CREATE UNIQUE INDEX halves ON plans ((id / 2))',
                'CREATE TABLE made AS SELECT 1 / (id - 2) AS id FROM plans',
                'DROP TABLE doomed, missing',
                'INSERT INTO plans VALUES (4, 40), (1, 0)',
            ],
            [
                'CALL adds_twice()',
                'CREATE UNIQUE INDEX CONCURRENTLY halves ON plans ((id / 2))',
                'DO $$ BEGIN CREATE TABLE made (id INT); COMMIT; DROP TABLE missing; END $$',
            ],
            [
                'CREATE TABLE IF NOT EXISTS doomed (id INT)',
                'DROP INDEX IF EXISTS halves',
                'DROP TABLE IF EXISTS made',
                'DELETE FROM plans WHERE id > 3',
                'CREATE OR REPLACE PROCEDURE adds_twice() LANGUAGE plpgsql AS $$ BEGIN INSERT INTO plans VALUES (4, 40); COMMIT; INSERT INTO plans VALUES (4, 40); END $$',
            ],
        ];
    }

    #[DataProvider('statements')]
    public function testCancelStopsAStatementAndTheRunnerRecordsIt(Engine $engine, string $sql, bool $waits): void
    {
        $this->make($engine);
        $report = $waits ? $this->read($engine) : null;
        $runner = $this->begin("yield new RawSql('{$sql}', '{$sql}');");
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(static fn (): bool => $lock->holder()?->sql === $sql && $lock->holder()?->waits === $waits));

        [$code, $said, $err] = $this->type('cancel');

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertSame("Stopping after N s: {$sql}\nThe run ended.\n", $said);
        [$code, $said, $err] = $this->end($runner);
        $this->assertSame([1, ''], [$code, $said]);
        $this->assertStringStartsWith("PROJECT/migrations/20260101000001_change.php, step 1: It failed, and nothing of the migration is left.\n\n  {$sql}\n\nSQLSTATE[", $err);
        $this->assertSame(['done', $engine === Engine::MariaDB ? 'failed 1317' : 'failed 57014'], self::values(
            $this->administrator($engine, self::DATABASE),
            "SELECT CONCAT_WS(' ', state, error_code) FROM {$this->history()} ORDER BY id"
        ));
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
        // No row can be added to the history.
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();
        $other->exec(match ($engine) {
            Engine::MariaDB => 'UPDATE migrations_history SET batch = 1',
            Engine::PostgreSQL => 'LOCK TABLE migrations.history IN SHARE MODE',
        });

        $runner = $this->begin(self::RAW);
        $this->assertTrue(self::soon(fn (): bool => $this->waiting() === 1));
        $run = $lock->holder();

        $this->assertSame([true, null, false], [$run?->isShown, $run?->sql, $run?->waits]);
        $other->rollBack();
        $this->assertSame([0, self::DONE, ''], $this->end($runner));
    }

    #[DataProvider('engines')]
    public function testCancelStopsTheStatementOfARunnerThatDied(Engine $engine): void
    {
        $this->make($engine);
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();
        $other->exec('UPDATE plans SET price = 0 WHERE id = 1');
        $sql = 'UPDATE plans SET price = 5 WHERE id = 1';
        $runner = $this->begin("yield new RawSql('{$sql}', '{$sql}');");
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(fn (): bool => $lock->holder()?->sql === $sql && $this->waiting() === 1));
        $runner->kill();
        // A wait for a table would end here on MariaDB, which looks for its client once a second.
        usleep(1_200_000);
        $this->assertSame($sql, $lock->holder()?->sql, 'The server goes on with it.');

        [$code, $said] = $this->type('cancel');

        $this->assertSame([ExitCode::Done, "Stopping after N s: {$sql}\nThe run ended.\n"], [$code, $said]);
        $other->commit();
        $this->assertSame(['1: 0', '2: 20', '3: 30'], $this->rows());
    }

    #[DataProvider('engines')]
    public function testAnotherUserCannotStopIt(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $report = $this->read($engine);
        $runner = $this->begin(self::RAW);
        [$lock] = $this->lock($engine);
        $this->assertTrue(self::soon(static fn (): bool => $lock->holder()?->waits === true));

        [$code, $said, $err] = $this->type('cancel', self::OTHER);

        $this->assertSame([ExitCode::Failed, ''], [$code, $said]);
        $this->assertMatchesRegularExpression('~^The run is of (another user of the server|migrations_user), in session \d+, and only its own user can stop it, or an administrator of the server\.\n$~D', $err);

        // It can now see what every session executes, and not stop it.
        $administrator->exec(match ($engine) {
            Engine::MariaDB => 'GRANT PROCESS ON *.* TO ' . self::OTHER,
            Engine::PostgreSQL => 'GRANT pg_read_all_stats TO ' . self::OTHER,
        });
        [$code, $said, $err] = $this->type('cancel', self::OTHER);

        $this->assertSame([ExitCode::Failed, ''], [$code, $said]);
        $this->assertStringStartsWith('The server did not stop the run, which is of migrations_user', $err);
        $report->commit();
        $this->assertSame([0, self::DONE, ''], $this->end($runner));
    }

    #[DataProvider('waits')]
    public function testWatchSaysWhatARunWaitsFor(Engine $engine, bool $mayAsk, string $migration, string $line): void
    {
        $administrator = $this->make($engine);
        $mayAsk && $administrator->exec('GRANT PROCESS ON *.* TO ' . self::USER);
        $other = $this->connect($engine, self::DATABASE, self::USER);
        $other->beginTransaction();
        $other->exec('UPDATE plans SET price = 0 WHERE id = 1');
        $this->begin($migration);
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
            '~^The run is of migrations_user( from \S+)?, in session \d+\.\n\n(ALTER|UPDATE) .+\n  \d s: '
            . str_replace(['OTHER', 'LATER'], [self::session($engine, $other), self::session($engine, $later)], $line)
            . '\n\nThe run ended\.\n$~D',
            $said
        );
    }

    /** @return iterable<string, array{Engine, bool, string, string}> */
    public static function waits(): iterable
    {
        $update = "yield Update::create()->table('plans')->set('price', 1)->where(Expr::eq('id', 1));";

        yield 'a table, on MariaDB' => [Engine::MariaDB, true, self::RAW, 'waiting for a lock\. Sessions with a transaction open, the oldest first: OTHER, LATER\. Sessions that wait behind it: 1\.'];

        yield 'a table, with no privilege to ask' => [Engine::MariaDB, false, self::RAW, 'waiting for a lock\.'];

        yield 'a row, on MariaDB' => [Engine::MariaDB, true, $update, 'waiting for a lock\. Sessions that block it: OTHER\. Sessions that wait behind it: 1\.'];

        yield 'a row, with no privilege to ask' => [Engine::MariaDB, false, $update, 'running\.'];

        yield 'a table, on PostgreSQL' => [Engine::PostgreSQL, false, self::RAW, 'waiting for a lock\. Sessions that block it: OTHER\. Sessions that wait behind it: 1\.'];

        yield 'a row, on PostgreSQL' => [Engine::PostgreSQL, false, $update, 'waiting for a lock\. Sessions that block it: OTHER\. Sessions that wait behind it: 1\.'];
    }

    /** Makes the database, with tables that a migration made, and gives a connection to it with every right. */
    protected function make(Engine $engine): PDO
    {
        $administrator = parent::make($engine);
        $this->file(
            '00_tables',
            'CREATE TABLE plans (id INT PRIMARY KEY, price INT)',
            'INSERT INTO plans VALUES (1, 10), (2, 20), (3, 30)',
            'CREATE TABLE notes (id INT)'
        );
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);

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
        // MariaDB's list of transactions stays as it was while it is read more than ten times a second.
        $count = self::values($this->administrator($this->engine()), match ($this->engine()) {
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

    /** @return array{RunLock, Database} the lock of a run, on a connection of its own unless one is given */
    private function lock(Engine $engine, string $limit = '1s', ?Policy $policy = null, ?PDO $on = null): array
    {
        $policy = ($policy ?? Policy::create())->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($on ?? $this->connect($engine, self::DATABASE, self::USER), 'test'), $policy, new LockTimeout($limit));

        return [new RunLock($database, $policy), $database];
    }

    /**
     * @param Closure(int): void $pause what happens in the place of each pause
     * @param null|PDO           $on    another connection than one of the project's user
     *
     * @return array{Retries, Database}
     */
    private function retries(Engine $engine, Closure $pause, string $limit = '1s', ?PDO $on = null): array
    {
        [, $database] = $this->lock($engine, $limit, on: $on);

        return [new Retries($database, static function (): void {}, $pause), $database];
    }

    /**
     * Starts a run that applies one more migration, and gives it back when it is at it.
     *
     * @param string $body the body of its `up()`
     */
    private function begin(string $body, string $limit = 'none'): RunningCommand
    {
        $this->build('01_change', $body);

        return $this->startMigrate("--lock-timeout={$limit}");
    }

    /** @return array{int, string, string} how a run ended, and what it said since its last line that was read */
    private function end(RunningCommand $runner): array
    {
        [$code, $out, $err] = $runner->end();

        return [$code, $this->letters($out), $this->letters($err)];
    }

    /** @return list<mixed> the columns of the table, as another session sees them */
    private function columns(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT column_name FROM information_schema.columns WHERE table_name = 'plans' AND table_schema IN ('public', '" . self::DATABASE . "') ORDER BY ordinal_position");
    }

    /** @return list<list<mixed>> what is in the database: tables with their columns and indexes, rows, rights, and settings of the server */
    private function everything(): array
    {
        $administrator = $this->administrator($this->engine(), self::DATABASE);
        $schema = $this->engine() === Engine::MariaDB ? self::DATABASE : 'public';

        return array_map(static fn (string $sql): array => self::values($administrator, $sql), [
            "SELECT CONCAT(table_name, ' ', table_type) FROM information_schema.tables WHERE table_schema = '{$schema}' ORDER BY 1",
            "SELECT CONCAT(table_name, ' ', column_name) FROM information_schema.columns WHERE table_schema = '{$schema}' ORDER BY 1",
            "SELECT CONCAT(id, ' ', price) FROM plans ORDER BY 1",
            ...match ($this->engine()) {
                Engine::MariaDB => [
                    "SELECT CONCAT(table_name, ' ', index_name, ' ', non_unique) FROM information_schema.statistics WHERE table_schema = '{$schema}' ORDER BY 1",
                    'SELECT id FROM kept ORDER BY 1',
                    "SELECT CONCAT(grantee, ' ', table_name, ' ', privilege_type) FROM information_schema.table_privileges WHERE table_schema = '{$schema}' ORDER BY 1",
                    "SELECT CONCAT(grantee, ' ', table_name, ' ', column_name, ' ', privilege_type) FROM information_schema.column_privileges WHERE table_schema = '{$schema}' ORDER BY 1",
                    "SELECT CONCAT(@@global.max_statement_time, ' ', @@global.innodb_print_all_deadlocks)",
                ],
                Engine::PostgreSQL => ["SELECT indexdef FROM pg_indexes WHERE schemaname = '{$schema}' ORDER BY 1"],
            },
        ]);
    }

    /** @return list<mixed> its rows */
    private function rows(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT CONCAT(id, ': ', price) FROM plans ORDER BY id");
    }
}
