<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\Migrations\RunCancel;
use Rak200\Migrations\RunLock;
use Rak200\Migrations\Tests\Fixtures\FakePdo;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function str_starts_with;

/**
 * What it tells the server and what it says, by what the server answers. That the statement stops is for
 * the database group to prove.
 *
 * @internal
 */
#[CoversClass(RunCancel::class)]
final class RunCancelTest extends TestCase
{
    private const string PGSQL_CANCEL = "SELECT pg_cancel_backend(pid) FROM pg_stat_activity WHERE pid = ? AND state = 'active' AND query_start = ?::timestamptz";

    /** MariaDB's error for a statement that is over. */
    private const int NO_SUCH_STATEMENT = 1957;

    private const string ENDED = "The run ended.\n";

    private const string STOPPED = "Stopping after 12 s: ALTER TABLE t ADD a INT\n";

    /** A run that executes a statement, as the server shows it. */
    private const array RUN = ['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => 'ALTER TABLE t ADD a INT', 'statement' => '900', 'seconds' => '12.5', 'waits' => 1];

    /** The same between two statements. */
    private const array IDLE = ['sql' => null, 'statement' => null] + self::RUN;

    private const array NEXT = ['sql' => 'UPDATE t SET a = 1', 'statement' => '901', 'seconds' => '0.1'] + self::RUN;

    /** One that the server does not show. */
    private const array HIDDEN = ['user' => null, 'shown' => 0] + self::IDLE;

    /** @var list<int> */
    private array $pauses = [];

    /** @var list<array{string, list<null|int|string>}> what the server was told */
    private array $told = [];

    public function testWithNoRunNothingIsStopped(): void
    {
        $this->assertSame([ExitCode::Done, "No run is going on in db-1/app, so nothing was stopped.\n", ''], $this->stop([]));
        $this->assertSame([[], []], [$this->told, $this->pauses]);
    }

    public function testMariaDbIsToldTheNumberOfTheStatement(): void
    {
        $this->assertSame([ExitCode::Done, self::STOPPED . self::ENDED, ''], $this->stop([self::RUN]));
        $this->assertSame([[['KILL SOFT QUERY ID 900', []]], [100000]], [$this->told, $this->pauses]);
    }

    public function testPostgreSqlIsToldTheSessionAndWhenTheStatementBegan(): void
    {
        $began = '2026-12-26 14:18:40.878583+00';

        $this->assertSame([ExitCode::Done, self::STOPPED . self::ENDED, ''], $this->stop([['statement' => $began] + self::RUN], Engine::PostgreSQL));
        $this->assertSame([[self::PGSQL_CANCEL, [61, $began]]], $this->told);
    }

    /**
     * @param list<array<string, mixed>> $looks
     * @param list<string>               $told
     */
    #[DataProvider('courses')]
    public function testItFollowsTheRunToItsEnd(array $looks, string $said, array $told): void
    {
        $this->assertSame([ExitCode::Done, $said, ''], $this->stop($looks));
        $this->assertSame($told, array_map(static fn (array $told): string => $told[0], $this->told));
        $this->assertCount(count(array_filter($looks, static fn (array $look): bool => $look['session'] === 61)), $this->pauses);
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string, list<string>}> */
    public static function courses(): iterable
    {
        yield 'from between two statements' => [[self::IDLE, self::IDLE, self::RUN], self::STOPPED . self::ENDED, ['KILL SOFT QUERY ID 900']];

        yield 'while the server undoes the statement' => [[self::RUN, self::RUN, self::RUN], self::STOPPED . self::ENDED, ['KILL SOFT QUERY ID 900']];

        yield 'when it goes on to another statement' => [
            [self::RUN, self::IDLE, self::NEXT],
            self::STOPPED . "Stopping after 0 s: UPDATE t SET a = 1\n" . self::ENDED,
            ['KILL SOFT QUERY ID 900', 'KILL SOFT QUERY ID 901'],
        ];

        yield 'when it ends by itself' => [[self::IDLE], "The run ended by itself, and nothing was stopped.\n", []];

        yield 'when another run starts at once' => [[self::RUN, ['session' => 62] + self::NEXT], self::STOPPED . self::ENDED, ['KILL SOFT QUERY ID 900']];

        // A session that is ending is there no more, and its lock can be.
        yield 'when it is not shown as it ends' => [[self::RUN, self::HIDDEN, self::HIDDEN], self::STOPPED . self::ENDED, ['KILL SOFT QUERY ID 900']];

        yield 'when it is not shown for a moment' => [[self::HIDDEN, self::IDLE, self::HIDDEN], "The run ended by itself, and nothing was stopped.\n", []];

        yield 'when the first look shows nothing of it' => [[self::HIDDEN, self::RUN], self::STOPPED . self::ENDED, ['KILL SOFT QUERY ID 900']];
    }

    #[DataProvider('engines')]
    public function testAStatementThatIsOverIsNotStopped(Engine $engine): void
    {
        $over = $engine === Engine::MariaDB ? FakePdo::error('HY000', self::NO_SUCH_STATEMENT) : false;

        $said = $this->stop([self::RUN, self::NEXT], $engine, FakePdo::series($over, true));

        $this->assertSame([ExitCode::Done, "Stopping after 0 s: UPDATE t SET a = 1\n" . self::ENDED, ''], $said);
        $this->assertCount(2, $this->told);
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    public function testOnlyItsUserCanStopIt(): void
    {
        $this->assertSame(
            [ExitCode::Failed, '', "The run is of another user of the server, in session 61, and only its own user can stop it, or an administrator of the server.\n"],
            $this->stop([self::HIDDEN, self::HIDDEN])
        );
        $this->assertCount(1, $this->pauses);
    }

    public function testItSaysWhyTheServerRefuses(): void
    {
        $said = $this->stop([self::RUN], answer: FakePdo::error('42000', 1095, 'You are not owner of thread 61'));

        $this->assertSame([ExitCode::Failed, '', "The server did not stop the run, which is of deployer, in session 61. It says: You are not owner of thread 61\n"], $said);
        $this->assertSame([], $this->pauses);
    }

    public function testItGivesUpOnARunThatExecutesNothing(): void
    {
        $looks = [];

        for ($look = 0; $look < 200; ++$look) {
            $looks[] = self::IDLE;
        }

        $this->assertSame(
            [ExitCode::Busy, '', "The run is of deployer, in session 61, and executes nothing that can be stopped now. The server ends a session that does nothing, after 10 minutes at the most.\n"],
            $this->stop($looks)
        );
        $this->assertSame([100, [100000]], [count($this->pauses), array_unique($this->pauses)]);
    }

    public function testItGivesTheServerTenSecondsToEndTheStatement(): void
    {
        $looks = [self::IDLE, self::IDLE];

        for ($look = 0; $look < 200; ++$look) {
            $looks[] = self::RUN;
        }

        $this->assertSame(
            [ExitCode::Busy, self::STOPPED, "The server was told to stop it, and has not ended it yet. To undo what a statement did can take as long as it took.\n"],
            $this->stop($looks)
        );
        $this->assertCount(102, $this->pauses);
    }

    /**
     * @param list<array<string, mixed>>                                                             $looks  the run at each look, until it ends
     * @param Closure(): (bool|int|list<array<string, mixed>>|PDOException|string)|PDOException|true $answer what the server says when it is told to stop a statement
     *
     * @return array{ExitCode, string, string} how it ended, and what went to each output
     */
    private function stop(array $looks, Engine $engine = Engine::MariaDB, bool|Closure|PDOException $answer = true): array
    {
        $holder = FakePdo::series(...[...array_map(static fn (array $run): array => [$run], $looks), []]);
        $pdo = match ($engine) {
            Engine::MariaDB => new FakePdo('mysql', '12.3.4-MariaDB-ubu2404', ['SELECT CONCAT' => 'db-1/app', 'SELECT l.' => $holder, 'KILL' => $answer]),
            Engine::PostgreSQL => new FakePdo('pgsql', '18.7', ['SELECT CONCAT' => '7412/app', 'SELECT l.' => $holder, 'SELECT pg_cancel_backend' => $answer]),
        };
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($pdo, 'production'), $policy);
        $out = '';
        $err = '';

        $code = new RunCancel($database, new RunLock($database, $policy), static function (string $text) use (&$out): void {
            $out .= $text;
        }, static function (string $text) use (&$err): void {
            $err .= $text;
        }, function (int $microseconds): void {
            $this->pauses[] = $microseconds;
        })->stop();
        $this->told = array_values(array_filter($pdo->ran, static fn (array $ran): bool => str_starts_with($ran[0], 'KILL') || str_starts_with($ran[0], 'SELECT pg_cancel_backend')));

        return [$code, $out, $err];
    }
}
