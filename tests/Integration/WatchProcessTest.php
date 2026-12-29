<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\Tests\Fixtures\Processes;
use Rak200\Migrations\Tests\Fixtures\RunningCommand;

use function array_slice;
use function count;
use function posix_kill;

/**
 * The `watch` that `migrate` starts beside it: what it says there, and what is left when one of the two is
 * gone.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers and the system do with two processes; the lines are the unit suite's
#[Group('database')]
final class WatchProcessTest extends CommandTestCase
{
    private const string CHANGE = 'ALTER TABLE plans ADD COLUMN name INT';

    /** The numbers of the signals, which PHP has in an extension that a test should not need. */
    private const int KILL = 9;

    private const int GO_ON = 18;

    private const int STOP = 19;

    #[DataProvider('engines')]
    public function testWhatAStatementWaitsForIsUnderItsMigration(Engine $engine): void
    {
        [$runner, $holder, $watch] = $this->waiting($engine);
        $change = self::CHANGE;
        // MariaDB says no more than this to a user without a privilege for it.
        $line = match ($engine) {
            Engine::MariaDB => 'waiting for a lock\.',
            Engine::PostgreSQL => 'waiting for a lock\. Sessions that block it: \d+\. Sessions that wait behind it: 0\.',
        };

        $this->assertMatchesRegularExpression("~^  {$change}\n    \\d s: {$line}\n$~D", $runner->line() . $runner->line());

        $holder->commit();

        $this->assertSame([0, "  Applied in N s.\n\nApplied: 1.\n", ''], $this->end($runner));
        $this->assertSame('', Processes::state($watch));
    }

    /** With the connection of the runner, that process would keep the run's session on the server while it lives. */
    #[DataProvider('engines')]
    public function testTheLockIsFreeAfterItsRunnerIsKilled(Engine $engine): void
    {
        [$runner, $holder, $watch] = $this->waiting($engine);
        // So that it cannot end by itself.
        posix_kill($watch, self::STOP);

        try {
            $runner->kill();
            $this->assertTrue(self::soon(static fn (): bool => !$runner->isRunning()));
            $holder->commit();

            $this->assertTrue(self::soon(fn (): bool => $this->type('status --check')[0] !== ExitCode::Busy), 'The lock is not free.');
            $this->assertSame('T', Processes::state($watch), 'It was there all the time.');

            posix_kill($watch, self::GO_ON);
            $this->assertTrue(self::soon(static fn (): bool => Processes::state($watch) === ''), 'It ends when its runner is gone.');
        } finally {
            posix_kill($watch, self::KILL);
        }
    }

    #[DataProvider('engines')]
    public function testARunGoesOnWithoutIt(Engine $engine): void
    {
        [$runner, $holder, $watch] = $this->waiting($engine);

        posix_kill($watch, self::KILL);
        $holder->commit();

        $this->assertSame([0, "  Applied in N s.\n\nApplied: 1.\n", ''], $this->end($runner));
    }

    #[DataProvider('engines')]
    public function testAUserWithOneConnectionAloneIsToldWhyItSaysNothing(Engine $engine): void
    {
        $administrator = $this->prepare($engine);
        $administrator->exec(match ($engine) {
            Engine::MariaDB => 'GRANT USAGE ON *.* TO ' . self::USER . ' WITH MAX_USER_CONNECTIONS 1',
            Engine::PostgreSQL => 'ALTER ROLE ' . self::USER . ' CONNECTION LIMIT 1',
        });
        // The last session ends on the server a moment after it ends here.
        $this->assertTrue(self::soon(static fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE user = '" . self::USER . "'",
            Engine::PostgreSQL => "SELECT COUNT(*) FROM pg_stat_activity WHERE usename = '" . self::USER . "'",
        }) === [0]));
        $administrator->beginTransaction();
        self::values($administrator, 'SELECT id FROM plans');

        $runner = $this->startMigrate();
        $said = $runner->line();
        $administrator->commit();

        $this->assertSame("  Nothing says what a statement waits for, since watch failed: The connection 'default' failed: SQLSTATE[" . ($engine === Engine::MariaDB ? 'HY000] [1226' : '08006] [7') . "].\n", $said);
        $this->assertSame([0, "  Applied in N s.\n\nApplied: 1.\n", ''], $this->end($runner));
    }

    #[DataProvider('engines')]
    public function testWhereNoProcessCanStartTheRunGoesOn(Engine $engine): void
    {
        $this->prepare($engine);
        $command = $this->command('migrate');

        $this->assertSame(
            [0, "SERVER/migrations_app, test\n\n20260101000001_change\n  Applied in N s.\n\nApplied: 1.\n", ''],
            $this->end($this->start([$command[0], '-d', 'disable_functions=proc_open', ...array_slice($command, 1)]))
        );
    }

    /** Makes the database, with a table that one migration made, and another that changes it. */
    private function prepare(Engine $engine): PDO
    {
        $administrator = $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT PRIMARY KEY)');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->file('01_change', self::CHANGE);

        return $administrator;
    }

    /**
     * Starts a run whose statement waits for a table that a session of the test read.
     *
     * @return array{RunningCommand, PDO, int} the run, that session, and the number of the process beside the run
     */
    private function waiting(Engine $engine): array
    {
        $administrator = $this->prepare($engine);
        $holder = $this->connect($engine, self::DATABASE, self::USER);
        $holder->beginTransaction();
        self::values($holder, 'SELECT id FROM plans');
        $runner = $this->startMigrate();
        $this->assertTrue(self::soon(static fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE state = 'Waiting for table metadata lock'",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1]));
        $children = $runner->children();
        $this->assertSame(1, count($children));

        return [$runner, $holder, $children[0]];
    }
}
