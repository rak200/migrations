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
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Exception\ChangedPlanException;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Migrations\Migration;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\NonTransactionalMigration;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Runner;
use Rak200\Migrations\State;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use WeakReference;

use function array_map;
use function array_reverse;
use function preg_match;
use function preg_replace;
use function rename;
use function rtrim;
use function str_repeat;
use function str_starts_with;
use function unlink;
use function usleep;
use function var_export;

/**
 * In which order it runs what the migrations have and writes of it, and what it says when one fails. What
 * the servers then keep is for the database group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(Runner::class)]
final class RunnerTest extends TestCase
{
    /** The error of a table that is not there. */
    private const array MISSING = ['42S02', 1146];

    /** The one of a connection that is lost. */
    private const array LOST = ['HY000', 2006];

    private const string BLOCKED = ' Until someone settles it with resolve, no migration runs.';

    /** A run of another session, as MariaDB shows it. */
    private const array HOLDER = [['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => null, 'statement' => null, 'seconds' => '0', 'waits' => 0]];

    private TemporaryFolder $folder;

    /** The server of the last run. */
    private FakePdo $pdo;

    private string $said = '';

    /** @var list<int> */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        $this->folder->mkdir('migrations');
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    #[DataProvider('engines')]
    public function testInATransactionItsRowGoesWithTheRest(Engine $engine): void
    {
        $file = $this->rows('00_rows', 'plans', 'notes');

        $plan = $this->runner($engine)->migrate();

        $this->assertSame([$file->path], self::paths($plan->migrations));
        $this->assertSame(
            ['lock', 'create', 'set', 'BEGIN', 'start in run 1', 'INSERT plans', 'INSERT notes', 'finish done 2', 'COMMIT', 'release'],
            $this->ran()
        );
        $this->assertMatchesRegularExpression('~^20260101000000_rows\n  Applied in 0\.\d s\.\n$~D', $this->said);
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    #[DataProvider('engines')]
    public function testOutsideOneItSaysAfterEachStatementHowFarItGot(Engine $engine): void
    {
        $this->build('00_a', "yield new RawSql('ALTER TABLE a FORCE', 'ALTER TABLE a FORCE'); yield new RawSql(['ALTER TABLE b FORCE'], ['ALTER TABLE b FORCE']);", NonTransactionalMigration::class);

        $this->runner($engine)->migrate();

        $this->assertSame([
            'lock', 'create', 'set',
            'BEGIN', 'start in run 1', 'COMMIT',
            'ALTER TABLE a FORCE', 'BEGIN', 'advance 1', 'COMMIT',
            'ALTER TABLE b FORCE', 'BEGIN', 'advance 2', 'COMMIT',
            'BEGIN', 'finish done 2', 'COMMIT',
            'release',
        ], $this->ran());
    }

    public function testEveryMigrationOfARunHasItsNumberAndStartsWithTheSameSettings(): void
    {
        $files = [$this->rows('00_a', 'a'), $this->rows('01_b', 'b')];

        $plan = $this->runner(answers: ['SELECT COALESCE(MAX(batch)' => 5])->migrate();

        $this->assertSame(self::paths($files), self::paths($plan->migrations));
        $this->assertSame([
            'lock', 'create',
            'set', 'BEGIN', 'start in run 5', 'INSERT a', 'finish done 1', 'COMMIT',
            'set', 'BEGIN', 'start in run 5', 'INSERT b', 'finish done 1', 'COMMIT',
            'release',
        ], $this->ran());
        $this->assertSame("20260101000000_a\n  Applied in N s.\n20260101000001_b\n  Applied in N s.\n", $this->said());
    }

    public function testAMigrationWithNoStatementIsRecordedToo(): void
    {
        $this->build('00_a', 'return [];');
        $this->build('01_b', 'return [];', NonTransactionalMigration::class);

        $this->runner()->migrate();

        $this->assertSame([
            'lock', 'create',
            'set', 'BEGIN', 'start in run 1', 'finish done 0', 'COMMIT',
            'set', 'BEGIN', 'start in run 1', 'COMMIT', 'BEGIN', 'finish done 0', 'COMMIT',
            'release',
        ], $this->ran());
    }

    public function testWithNothingPendingItTakesNoLockAndWritesNothing(): void
    {
        $this->assertSame([], $this->runner()->migrate()->migrations);
        $this->assertSame([[], ''], [$this->ran(), $this->said]);
        $this->assertNotContains('tables', $this->ran(true), 'It asks for them only for a plan.');
    }

    public function testThePlanIsWhatItWouldApplyAndRunsNothing(): void
    {
        $files = [$this->rows('00_a', 'a'), $this->build('01_b', "yield new RawSql('ALTER TABLE logs FORCE');"), $this->rows('02_c', 'logs')];

        $plan = $this->runner(answers: ['SELECT t.table_name' => [['name' => 'logs']], 'SELECT table_name AS name' => []])->plan();

        $this->assertSame(self::paths($files), self::paths($plan->migrations));
        $this->assertSame([true, false, false], array_map(static fn (PlannedMigration $migration): bool => $migration->inTransaction, $plan->migrations));
        $this->assertSame([[], ''], [$this->ran(), $this->said]);
    }

    public function testItLooksAgainOnceItHasTheLock(): void
    {
        $file = $this->rows('00_a', 'a');
        $runner = $this->runner(answers: [
            'SELECT table_comment' => FakePdo::series(false, 'rak200/migrations, format 1'),
            'SELECT h.*' => [$this->ranBefore($file)],
            // First there is no table, and then the one of the application.
            'SELECT EXISTS' => FakePdo::series(0, 0, 1),
        ]);

        $this->assertSame([], $runner->migrate()->migrations);
        $this->assertSame([['lock', 'release'], ''], [$this->ran(), $this->said]);
    }

    /** The server shows a run from then on, and it is this one. What was running before it was cut short. */
    public function testWithTheLockItLooksForNoOtherRun(): void
    {
        $file = $this->rows('00_a', 'a');
        $runner = $this->runner(answers: [
            'SELECT l.' => fn (): array => $this->ran() === [] ? [] : self::HOLDER,
            ...$this->history(['state' => 'running', 'statements_done' => 0, 'finished_at' => null] + $this->ranBefore($file)),
        ]);

        try {
            $runner->migrate();
            $this->fail('It took that for a run that goes on.');
        } catch (RefusedException $error) {
            $this->assertStringStartsWith("No migration runs:\n\n20260101000000_a stopped halfway: ", $error->getMessage());
        }

        $this->assertSame(['lock', 'release'], $this->ran());
    }

    public function testWhileAnotherRunGoesOnThereIsNone(): void
    {
        $this->rows('00_a', 'a');
        $answers = ['SELECT l.' => self::HOLDER, 'SELECT GET_LOCK' => 0];

        foreach ([$this->runner(answers: $answers)->plan(...), $this->runner(answers: $answers)->migrate(...)] as $run) {
            try {
                $run();
                $this->fail('There were two.');
            } catch (BusyException $error) {
                $this->assertSame('Another run is going on in db-1/app, so nothing ran. It is of deployer, in session 61.', $error->getMessage());
            }
        }

        // The lock is not its own, so it frees none.
        $this->assertSame(['lock'], $this->ran());
    }

    public function testARunThatLeavesItNothingToDoIsNotInTheWay(): void
    {
        $answers = ['SELECT l.' => self::HOLDER, 'SELECT GET_LOCK' => 0];

        $this->assertSame([], $this->runner(answers: $answers)->plan()->migrations);
        $this->assertSame([], $this->runner(answers: $answers)->migrate()->migrations);
    }

    public function testWhatStopsARunStopsAllOfItWithEveryReason(): void
    {
        $this->rows('00_a', 'a');
        $drops = $this->build('01_b', "yield new RawSql('DROP TABLE b');");
        $ends = $this->build('02_c', "yield new RawSql('COMMIT');");

        foreach (['plan' => [], 'migrate' => ['lock', 'release']] as $verb => $ran) {
            $runner = $this->runner();

            try {
                $verb === 'plan' ? $runner->plan() : $runner->migrate();
                $this->fail('It was taken.');
            } catch (RefusedException $error) {
                $this->assertStringStartsWith("No migration runs:\n\n{$drops->path}, step 1: ", $error->getMessage());
                $this->assertStringEndsWith("\n\n{$ends->path}, step 1: It opens or ends a transaction, and the run does that itself, with its history. Leave it out.", $error->getMessage());
            }

            $this->assertSame([$ran, ''], [$this->ran(), $this->said]);
        }
    }

    public function testItSaysWhatIsNotAsItShouldBeAndGoesOn(): void
    {
        $this->rows('01_b', 'b');
        $gone = new MigrationFile($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_gone.php')->path);

        $this->runner(answers: $this->history($this->ranBefore($gone)))->migrate();

        $this->assertSame(
            "warning: These ran, and have no file here:\n\n  20260101000000_gone\n\nEither this code is older than the database, or the files are gone, and a new database would not have what they did.\n\n"
            . "20260101000001_b\n  Applied in N s.\n",
            $this->said()
        );
        $this->assertNotContains('create', $this->ran());
    }

    /** The one who said yes saw the warnings with it. */
    public function testWhatWasShownRunsWithNoWarningAgain(): void
    {
        $this->rows('01_b', 'b');
        $gone = new MigrationFile($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_gone.php')->path);
        $answers = $this->history($this->ranBefore($gone));

        $shown = $this->runner(answers: $answers)->plan();
        $this->assertStringStartsWith('warning: These ran, and have no file here:', $this->said);

        $plan = $this->runner(answers: $answers)->migrate($shown);
        $this->assertSame([self::paths($shown->migrations), "20260101000001_b\n  Applied in N s.\n"], [self::paths($plan->migrations), $this->said()]);
    }

    /**
     * @param Closure(TemporaryFolder): mixed         $change  what happened after it was shown
     * @param array<string, Answer|Closure(): Answer> $answers what the server says after that
     */
    #[DataProvider('changes')]
    public function testWhenWhatIsPendingIsNotWhatWasShownNothingRuns(Closure $change, array $answers = []): void
    {
        $this->rows('00_a', 'a');
        $this->rows('01_b', 'b');
        $shown = $this->runner()->plan();
        $change($this->folder);

        try {
            $this->runner(answers: $answers)->migrate($shown);
            $this->fail('It ran something that nobody was shown.');
        } catch (ChangedPlanException $error) {
            $this->assertSame('What is pending is not what was shown any more, so nothing ran. Another run ended meanwhile, or a file changed.', $error->getMessage());
        }

        $this->assertSame([['lock', 'release'], ''], [$this->ran(), $this->said]);
    }

    /** @return iterable<string, array{0: Closure(TemporaryFolder): mixed, 1?: array<string, Answer>}> */
    public static function changes(): iterable
    {
        $insert = static fn (string $table): string => "yield Insert::create()->into('{$table}')->columns('id')->values(1);";

        yield 'one more' => [static fn (TemporaryFolder $folder): mixed => $folder->migration($insert('c'), 'migrations/20260101000002_c.php')];

        yield 'one less' => [static fn (TemporaryFolder $folder): mixed => unlink("{$folder->path}/migrations/20260101000000_a.php")];

        yield 'another name' => [static fn (TemporaryFolder $folder): mixed => rename("{$folder->path}/migrations/20260101000001_b.php", "{$folder->path}/migrations/20260101000001_c.php")];

        yield 'other SQL' => [static fn (TemporaryFolder $folder): mixed => $folder->migration($insert('c'), 'migrations/20260101000001_b.php')];

        yield 'another way to undo it' => [static fn (TemporaryFolder $folder): mixed => $folder->migration($insert('b'), 'migrations/20260101000001_b.php', down: "yield new RawSql('DELETE FROM b');")];

        yield 'outside a transaction' => [static fn (): null => null, ['SELECT t.table_name' => [['name' => 'b']], 'SELECT table_name AS name' => []]];
    }

    /** All of it, before this one has the lock or while it waits for that. */
    public function testWhatAnotherRunAppliedMeanwhileIsNoReasonToFail(): void
    {
        $file = $this->rows('00_a', 'a');
        $shown = $this->runner()->plan();
        $applied = $this->history($this->ranBefore($file));

        $this->assertSame([[], []], [$this->runner(answers: $applied)->migrate($shown)->migrations, $this->ran()]);

        $late = ['SELECT table_comment' => FakePdo::series(false, 'rak200/migrations, format 1'), 'SELECT EXISTS' => FakePdo::series(0, 0, 1)];
        $this->assertSame([[], ['lock', 'release']], [$this->runner(answers: $late + $applied)->migrate($shown)->migrations, $this->ran()]);
    }

    /** In a process that goes on, such as one that runs tests. */
    public function testItsConnectionIsNotKeptAfterItsLastUse(): void
    {
        $this->rows('00_a', 'a');
        $runner = $this->runner();
        $runner->migrate();
        $pdo = WeakReference::create($this->pdo);

        unset($runner, $this->pdo);

        $this->assertNull($pdo->get());
    }

    public function testItRecordsWhatUndoesEachOne(): void
    {
        $this->build('00_a', "yield Table::alter('a')->index(Index::create('i')->columns(['b']));");
        $this->rows('01_b', 'b');
        $this->folder->migration("yield Insert::create()->into('c')->columns('id')->values(1);", 'migrations/20260101000002_c.php', down: "yield new RawSql('DELETE FROM c');");

        $this->runner()->migrate();

        $this->assertSame([
            '{"format":1,"transaction":false,"erases":false,"steps":[[{"sql":"ALTER TABLE `a` DROP INDEX `i`","parameters":[]}]]}',
            null,
            '{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"DELETE FROM c","parameters":[]}]]}',
        ], $this->added(11));
    }

    public function testItRecordsWhatItWasGivenThatChangesWhatItMayDo(): void
    {
        $this->rows('00_late', 'a');
        $newest = new MigrationFile($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000001_newest.php')->path);
        $late = [new Version('20260101000000'), new Version('20250101000000')];

        $this->runner(answers: $this->history($this->ranBefore($newest)), policy: static fn (Policy $policy): Policy => $policy->turnOffIn('test', Rule::NoDrop)->turnOffIn('other', Rule::StrictMode), late: $late)->migrate();

        $this->assertSame(['["NoDrop off","RightDatabase off","--allow-out-of-order=20260101000000","--allow-out-of-order=20250101000000"]'], $this->flags());
    }

    /** Its rows alone can be there then, and not what else it did. */
    public function testItRecordsThatWhatStoppedWasInATransaction(): void
    {
        $this->rows('00_a', 'a');
        $missing = FakePdo::error(...self::MISSING);

        $this->failure(['INSERT INTO `a`' => $missing, 'SHOW WARNINGS' => [['Code' => 1196]]]);
        $this->assertSame(['["RightDatabase off"]', '["RightDatabase off","in a transaction"]'], $this->flags());

        $this->failure(['INSERT INTO `a`' => $missing]);
        $this->assertSame(['["RightDatabase off"]', '["RightDatabase off"]'], $this->flags());
    }

    public function testTheRulesThatAreOffInItsEnvironmentAreOff(): void
    {
        $file = $this->build('00_a', "yield new RawSql('DROP TABLE a');");

        $plan = $this->runner(policy: static fn (Policy $policy): Policy => $policy->turnOffIn('test', Rule::NoDrop))->migrate();

        $this->assertSame([[$file->path], [Rule::NoDrop, Rule::RightDatabase]], [self::paths($plan->migrations), $plan->off]);
        $this->assertContains('DROP TABLE a', $this->ran());
    }

    /** One that an earlier migration of the same run made. */
    public function testItAsksForTheTablesWithNoTransactionsBeforeEachMigration(): void
    {
        $this->rows('00_a', 'logs');

        $plan = $this->runner(answers: ['SELECT t.table_name' => FakePdo::series([], [['name' => 'logs']]), 'SELECT table_name AS name' => []])->migrate();

        $this->assertTrue($plan->migrations[0]->inTransaction);
        $this->assertSame(
            ['lock', 'tables', 'create', 'set', 'tables', 'BEGIN', 'start in run 1', 'COMMIT', 'BEGIN', 'INSERT logs', 'COMMIT', 'BEGIN', 'advance 1', 'COMMIT', 'BEGIN', 'finish done 1', 'COMMIT', 'release'],
            $this->ran(true)
        );
    }

    public function testWhenItCannotAskNothingOfTheMigrationRan(): void
    {
        $file = $this->rows('00_a', 'a');

        [$error, $cause] = $this->failure(['SELECT t.table_name' => FakePdo::series([], $lost = FakePdo::error(...self::LOST))]);

        $this->assertSame(["{$file->path}: Nothing of it ran.\n\nIt failed.", null, $lost], [$error->getMessage(), $error->state, $cause]);
        $this->assertSame(['lock', 'create', 'set', 'release'], $this->ran());
    }

    /**
     * @param array<string, Answer|Closure(): Answer> $answers what fails
     * @param null|int                                $step    the one that it names
     * @param list<string>                            $ran     from its first transaction on
     */
    #[DataProvider('wholes')]
    public function testWhenOneInATransactionFails(array $answers, ?int $step, string $what, ?State $state, array $ran): void
    {
        $file = $this->rows('00_a', 'a', 'b');
        $this->rows('01_b', 'c');

        [$error] = $this->failure($answers);

        $sql = $step === null ? '' : "\n\n  INSERT INTO `" . ($step === 1 ? 'a' : 'b') . '` (`id`) VALUES (?)';
        $this->assertSame([$file->path . ($step === null ? '' : ", step {$step}") . ": {$what}{$sql}\n\nIt failed.", $state], [$error->getMessage(), $error->state]);
        $this->assertSame(['lock', 'create', 'set', ...$ran, 'release'], $this->ran());
        $this->assertSame("20260101000000_a\n", $this->said);
    }

    /** @return iterable<string, array{array<string, Answer|Closure(): Answer>, ?int, string, ?State, list<string>}> */
    public static function wholes(): iterable
    {
        $undone = 'It failed, and nothing of the migration is left.';
        $missing = FakePdo::error(...self::MISSING);
        $lost = FakePdo::error(...self::LOST);
        $recorded = ['BEGIN', 'start in run 1', 'finish failed 0 1146', 'COMMIT'];

        yield 'at its first statement' => [['INSERT INTO `a`' => $missing], 1, $undone, State::Failed, ['BEGIN', 'start in run 1', 'INSERT a', 'ROLLBACK', 'warnings', ...$recorded]];

        yield 'at a later one' => [['INSERT INTO `b`' => $missing], 2, $undone, State::Failed, ['BEGIN', 'start in run 1', 'INSERT a', 'INSERT b', 'ROLLBACK', 'warnings', ...$recorded]];

        yield 'at its end' => [['COMMIT' => FakePdo::series($missing, true)], null, $undone, State::Failed, ['BEGIN', 'start in run 1', 'INSERT a', 'INSERT b', 'finish done 2', 'COMMIT', 'ROLLBACK', 'warnings', ...$recorded]];

        yield 'and rows stay' => [
            ['INSERT INTO `b`' => $missing, 'SHOW WARNINGS' => [['Code' => 1196]]],
            2,
            'It failed, and rows that the migration wrote to a table with no transactions stay.' . self::BLOCKED,
            State::Stopped,
            ['BEGIN', 'start in run 1', 'INSERT a', 'INSERT b', 'ROLLBACK', 'warnings', 'BEGIN', 'start in run 1', 'finish stopped 1 1146', 'COMMIT'],
        ];

        yield 'at its end, and rows stay' => [
            ['COMMIT' => FakePdo::series($missing, true), 'SHOW WARNINGS' => [['Code' => 1196]]],
            null,
            'It failed, and rows that the migration wrote to a table with no transactions stay.' . self::BLOCKED,
            State::Stopped,
            ['BEGIN', 'start in run 1', 'INSERT a', 'INSERT b', 'finish done 2', 'COMMIT', 'ROLLBACK', 'warnings', 'BEGIN', 'start in run 1', 'finish stopped 2 1146', 'COMMIT'],
        ];

        $unknown = 'It failed or was cut short, and that could not be written to the history. Either all of the migration is there, or nothing.';

        yield 'as its connection is lost' => [['INSERT INTO `b`' => $lost, 'ROLLBACK' => $lost, 'SHOW WARNINGS' => $lost], 2, $unknown, null, ['BEGIN', 'start in run 1', 'INSERT a', 'INSERT b', 'ROLLBACK', 'warnings']];

        yield 'and the history cannot be written' => [['INSERT INTO `app`.`migrations_history`' => $missing], null, $unknown, null, ['BEGIN', 'start in run 1', 'ROLLBACK', 'warnings', 'BEGIN', 'start in run 1', 'ROLLBACK']];
    }

    /**
     * @param array<string, Answer|Closure(): Answer> $answers what fails
     * @param null|int                                $step    the one that it names
     * @param list<string>                            $ran     after its row was added
     */
    #[DataProvider('parts')]
    public function testWhenOneOutsideATransactionFails(array $answers, ?int $step, string $what, State $state, array $ran): void
    {
        $file = $this->build('00_a', "yield new RawSql('ALTER TABLE a FORCE'); yield new RawSql(['ALTER TABLE b FORCE', 'ALTER TABLE c FORCE']);");
        $this->rows('01_b', 'c');

        [$error] = $this->failure($answers);

        $sql = $step === null ? '' : "\n\n  ALTER TABLE " . ($step === 1 ? 'a' : 'b') . ' FORCE';
        $this->assertSame([$file->path . ($step === null ? '' : ", step {$step}") . ": {$what}{$sql}\n\nIt failed.", $state], [$error->getMessage(), $error->state]);
        $this->assertSame(['lock', 'create', 'set', 'BEGIN', 'start in run 1', 'COMMIT', ...$ran, 'release'], $this->ran());
        $this->assertSame("20260101000000_a\n", $this->said);
    }

    /** @return iterable<string, array{array<string, Answer|Closure(): Answer>, ?int, string, State, list<string>}> */
    public static function parts(): iterable
    {
        $missing = FakePdo::error(...self::MISSING);
        $lost = FakePdo::error(...self::LOST);
        $first = ['ALTER TABLE a FORCE', 'BEGIN', 'advance 1', 'COMMIT'];
        $rest = ['ALTER TABLE b FORCE', 'BEGIN', 'advance 2', 'COMMIT', 'ALTER TABLE c FORCE', 'BEGIN', 'advance 3', 'COMMIT'];
        $unknown = 'It failed or was cut short, and that could not be written to the history.' . self::BLOCKED;

        yield 'at its first statement' => [['ALTER TABLE a' => $missing], 1, 'It failed, and nothing of the migration is left.', State::Failed, ['ALTER TABLE a FORCE', 'ROLLBACK', 'BEGIN', 'finish failed 0 1146', 'COMMIT']];

        yield 'at a later one' => [['ALTER TABLE b' => $missing], 2, 'It failed, and a part of the migration is there, or can be. Before this statement, 1 of 3 ran.' . self::BLOCKED, State::Stopped, [...$first, 'ALTER TABLE b FORCE', 'ROLLBACK', 'BEGIN', 'finish stopped 1 1146', 'COMMIT']];

        yield 'as its connection is lost' => [['ALTER TABLE a' => $lost, 'ROLLBACK' => $lost], 1, $unknown, State::Running, ['ALTER TABLE a FORCE', 'ROLLBACK']];

        yield 'and that cannot be written' => [['ALTER TABLE a' => $missing, 'UPDATE `app`.`migrations_history` SET state = ' => $lost], 1, $unknown, State::Running, ['ALTER TABLE a FORCE', 'ROLLBACK', 'BEGIN', 'finish failed 0 1146', 'ROLLBACK']];

        yield 'after a statement ran' => [['UPDATE `app`.`migrations_history` SET statements_done' => FakePdo::series(1, $lost)], 2, 'It ran, and that could not be written to the history.' . self::BLOCKED, State::Running, [...$first, 'ALTER TABLE b FORCE', 'BEGIN', 'advance 2', 'ROLLBACK']];

        yield 'after all of them ran' => [['UPDATE `app`.`migrations_history` SET state = ' => $lost], null, 'All of it ran, and that could not be written to the history.' . self::BLOCKED, State::Running, [...$first, ...$rest, 'BEGIN', 'finish done 3', 'ROLLBACK']];
    }

    public function testNothingRunsBeforeItsRowIsThere(): void
    {
        $file = $this->build('00_a', "yield new RawSql('ALTER TABLE a FORCE');");

        [$error] = $this->failure(['INSERT INTO `app`.`migrations_history`' => FakePdo::error(...self::MISSING)]);

        $this->assertSame(["{$file->path}: Nothing of it ran, since the history could not be written.\n\nIt failed.", null], [$error->getMessage(), $error->state]);
        $this->assertSame(['lock', 'create', 'set', 'BEGIN', 'start in run 1', 'ROLLBACK', 'release'], $this->ran());
    }

    public function testAFirstStatementThatCanHaveLeftAPartBlocksTheNextRun(): void
    {
        $file = $this->build('00_a', "yield new RawSql('CALL p()');");

        [$error] = $this->failure(['CALL' => FakePdo::error(...self::MISSING)]);

        $this->assertSame(["{$file->path}, step 1: It failed, and a part of the migration is there, or can be. Before this statement, 0 of 1 ran." . self::BLOCKED . "\n\n  CALL p()\n\nIt failed.", State::Stopped], [$error->getMessage(), $error->state]);
        $this->assertContains('finish stopped 0 1146', $this->ran());
    }

    public function testATransactionThatAProcedureLeavesOpenIsUndone(): void
    {
        $file = $this->build('00_a', "yield new RawSql('CALL p()');");

        [$error] = $this->failure(['CALL' => fn (): bool => $this->pdo->beginTransaction()]);

        $this->assertSame(["{$file->path}, step 1: It failed, and a part of the migration is there, or can be. Before this statement, 0 of 1 ran." . self::BLOCKED . "\n\n  CALL p()\n\nIt left a transaction open. It needs a COMMIT at its end.", State::Stopped], [$error->getMessage(), $error->state]);
        // The BEGIN after it is the procedure's.
        $this->assertSame(['lock', 'create', 'set', 'BEGIN', 'start in run 1', 'COMMIT', 'CALL p()', 'BEGIN', 'ROLLBACK', 'BEGIN', 'finish stopped 0', 'COMMIT', 'release'], $this->ran());
    }

    /** @param class-string<Migration> $interface */
    #[DataProvider('interfaces')]
    public function testWhatWaitedForALockIsTriedAgain(string $interface): void
    {
        $this->build('00_a', "yield Insert::create()->into('a')->columns('id')->values(1);", $interface);

        $this->runner(answers: ['INSERT INTO `a`' => FakePdo::series(FakePdo::error('HY000', 1205), FakePdo::error('40001', 1213), 1)])->migrate();

        $this->assertSame([1, 2], $this->pauses);
        $this->assertSame(
            "20260101000000_a\n"
            . "  Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n"
            . "  Another session has a lock that it needs, so it gave up. It tries again in 2 s.\n"
            . "  Applied in N s.\n",
            $this->said()
        );
    }

    /** @return iterable<string, array{class-string<Migration>}> */
    public static function interfaces(): iterable
    {
        yield 'in a transaction' => [Migration::class];

        yield 'outside one' => [NonTransactionalMigration::class];
    }

    /** A second try that fails before its first statement is not at the one where the first gave up. */
    public function testWhereItFailedIsWhereTheLastTryDid(): void
    {
        $file = $this->rows('00_a', 'a', 'b');

        [$error] = $this->failure([
            'INSERT INTO `b`' => FakePdo::error('HY000', 1205),
            'INSERT INTO `app`.`migrations_history`' => FakePdo::series(7, FakePdo::error(...self::MISSING), 7),
        ]);

        $this->assertSame("{$file->path}: It failed, and nothing of the migration is left.\n\nIt failed.", $error->getMessage());
    }

    #[DataProvider('texts')]
    public function testItShowsTheStatementWithNoValueAndNothingThatATerminalWouldObey(string $sql, string $shown): void
    {
        $file = $this->build('00_a', "yield Rak200\\SqlBuilder\\Dml\\Update::create()->table('a')->set('b', 'a secret'); yield new RawSql(" . var_export($sql, true) . ');', NonTransactionalMigration::class);

        [$error] = $this->failure([$sql => FakePdo::error('HY000', 1064, "No.\x1B[2K")]);

        $this->assertSame("{$file->path}, step 2: It failed, and a part of the migration is there, or can be. Before this statement, 1 of 2 ran." . self::BLOCKED . "\n\n{$shown}\n\nNo.\\u{1B}[2K", $error->getMessage());

        [$error] = $this->failure(['UPDATE `a`' => FakePdo::error(...self::MISSING)]);

        $this->assertStringContainsString('UPDATE `a` SET `b` = ?', $error->getMessage());
        $this->assertStringNotContainsString('a secret', $error->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'on more than one line' => ["\n    ALTER TABLE a\n        ADD b INT\n", "  ALTER TABLE a\n          ADD b INT"];

        yield 'with what a terminal would obey' => ["ALTER TABLE a /* \x1B[2K */ FORCE", '  ALTER TABLE a /* \u{1B}[2K */ FORCE'];

        yield 'with bytes that are no text' => ["ALTER TABLE a COMMENT 'caf\xE9'", "  ALTER TABLE a COMMENT 'caf\\xE9'"];

        $long = 'ALTER TABLE a COMMENT ' . str_repeat('é', 978);

        yield 'as long as it can be' => [$long, "  {$long}"];

        yield 'longer than that' => ["{$long}é", '  ALTER TABLE a COMMENT ' . str_repeat('é', 977) . '…'];
    }

    /** @param class-string<Migration> $interface */
    #[DataProvider('interfaces')]
    public function testItRecordsHowLongItTook(string $interface): void
    {
        $this->build('00_a', "yield Insert::create()->into('a')->columns('id')->values(1);", $interface);
        $slow = static fn (bool|PDOException $answer): Closure => static function () use ($answer): bool|PDOException {
            usleep(60_000);

            return $answer;
        };

        $this->runner(answers: ['INSERT INTO `a`' => $slow(true)])->migrate();
        $this->assertFinished(0.05, 0.5);
        $this->assertStringEndsWith("  Applied in 0.1 s.\n", $this->said);

        $this->failure(['INSERT INTO `a`' => $slow(FakePdo::error(...self::MISSING))]);
        $this->assertFinished(0.05, 0.5);
    }

    public function testItCanSayNothing(): void
    {
        $this->rows('00_a', 'a');
        $this->runner();

        $plan = new Runner(new Database(new Connection($this->pdo, 'test'), $policy = $this->policy()), $policy)->migrate();

        $this->assertCount(1, $plan->migrations);
        $this->assertContains('finish done 1', $this->ran());
    }

    /** Asserts how long the attempt took that was written last, in seconds. */
    private function assertFinished(float $least, float $most): void
    {
        foreach (array_reverse($this->pdo->ran) as [$sql, $values]) {
            if (str_starts_with($sql, 'UPDATE `app`.`migrations_history` SET state = ')) {
                $this->assertGreaterThanOrEqual($least * 1000, $values[2]);
                $this->assertLessThan($most * 1000, $values[2]);

                return;
            }
        }

        $this->fail('It did not end.');
    }

    /**
     * Writes a migration of the project, with the body of its `up()`.
     *
     * @param string                  $name      the two last digits of its version, and its name
     * @param class-string<Migration> $interface
     */
    private function build(string $name, string $body, string $interface = Migration::class): MigrationFile
    {
        return $this->folder->migration($body, "migrations/202601010000{$name}.php", $interface);
    }

    /** Writes one that adds a row to each table, which both servers run in a transaction. */
    private function rows(string $name, string ...$tables): MigrationFile
    {
        $body = '';

        foreach ($tables as $table) {
            $body .= "yield Insert::create()->into('{$table}')->columns('id')->values(1); ";
        }

        return $this->build($name, $body);
    }

    /**
     * The answers of a database with a history, of one migration.
     *
     * @param array<string, null|int|string> $row
     *
     * @return array<string, Answer>
     */
    private function history(array $row): array
    {
        return ['SELECT table_comment' => 'rak200/migrations, format 1', 'SELECT h.*' => [$row], 'SELECT EXISTS' => 1];
    }

    /** @return array<string, null|int|string> the row of a migration that ran */
    private function ranBefore(MigrationFile $file): array
    {
        $recorded = RecordedMigration::fromPlan(new PlannedMigration($file, new Target(new MariaDbDialect('12.3.4'))));

        return [
            'id' => 1,
            'module' => null,
            'version' => $file->version->value,
            'name' => $file->name,
            'direction' => 'up',
            'state' => 'done',
            'batch' => 1,
            'checksum' => $recorded->checksum,
            'file_checksum' => $recorded->fileChecksum,
            'dialect' => 'mariadb',
            'dialect_version' => '12.3.4',
            'sql' => $recorded->sql,
            'down_sql' => null,
            'statements_total' => 1,
            'statements_done' => 1,
            'error_code' => null,
            'started_at' => '2026-12-26 14:18:40.878583',
            'finished_at' => '2026-12-26 14:18:41.000000',
            'flags' => '[]',
        ];
    }

    private function policy(): Policy
    {
        return Policy::create()->targets('12.3', '18')->folders("{$this->folder->path}/migrations")->turnOff(Rule::RightDatabase);
    }

    /**
     * A runner on a database with nothing in it, unless the answers say more.
     *
     * @param array<string, Answer|Closure(): Answer> $answers
     * @param null|Closure(Policy): Policy            $policy
     * @param list<Version>                           $late
     */
    private function runner(Engine $engine = Engine::MariaDB, array $answers = [], ?Closure $policy = null, array $late = []): Runner
    {
        $answers += [
            'SELECT EXISTS' => 0,
            'SELECT l.' => [],
            'SELECT t.table_name' => [],
            'SELECT GET_LOCK' => 1,
            'SELECT pg_try_advisory_lock' => 1,
            'SELECT COALESCE(MAX(batch)' => 1,
            'INSERT INTO `app`.`migrations_history`' => 7,
            'INSERT INTO "migrations"."history"' => 7,
            'UPDATE `app`.`migrations_history`' => 1,
            'UPDATE "migrations"."history"' => 1,
            'SHOW WARNINGS' => [],
        ];
        $this->said = '';
        $this->pauses = [];
        $this->pdo = match ($engine) {
            Engine::MariaDB => new FakePdo('mysql', '12.3.4-MariaDB', ['SELECT CONCAT(' => 'db-1/app'] + $answers),
            Engine::PostgreSQL => new FakePdo('pgsql', '18.7', ['SELECT CONCAT(' => '7412/app'] + $answers),
        };
        $policy = $policy === null ? $this->policy() : $policy($this->policy());
        $database = new Database(new Connection($this->pdo, 'test'), $policy);
        $this->pdo->ran = [];

        return new Runner($database, $policy, function (string $text): void {
            $this->said .= $text;
        }, $late, function (int $seconds): void {
            $this->pauses[] = $seconds;
        });
    }

    /**
     * Runs what is pending, up to the migration that fails.
     *
     * @param array<string, Answer|Closure(): Answer> $answers what fails
     *
     * @return array{FailedMigrationException, mixed} what it throws, and the error it came from
     */
    private function failure(array $answers): array
    {
        try {
            $this->runner(answers: $answers)->migrate();
        } catch (FailedMigrationException $error) {
            return [$error, $error->getPrevious()];
        }

        $this->fail('It did not fail.');
    }

    /** @return list<null|int|string> the flags of each attempt that it added */
    private function flags(): array
    {
        return $this->added(19);
    }

    /** @return list<null|int|string> one of the values of each attempt that it added */
    private function added(int $which): array
    {
        $added = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            if (str_starts_with($sql, 'INSERT INTO `app`.`migrations_history`')) {
                $added[] = $values[$which];
            }
        }

        return $added;
    }

    /** What it said, with a letter in the place of each time. */
    private function said(): string
    {
        return (string) preg_replace('~Applied in \d+\.\d s~', 'Applied in N s', $this->said);
    }

    /**
     * What ran on the server but for what it only asks, in short where it is the runner's own.
     *
     * @param bool $asks whether the question for the tables with no transactions is there too
     *
     * @return list<string>
     */
    private function ran(bool $asks = false): array
    {
        $ran = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            $said = match (true) {
                str_starts_with($sql, 'SELECT GET_LOCK'), str_starts_with($sql, 'SELECT pg_try_advisory_lock') => 'lock',
                str_starts_with($sql, 'SELECT RELEASE_LOCK'), str_starts_with($sql, 'SELECT pg_advisory_unlock') => 'release',
                str_starts_with($sql, 'SET NAMES'), str_starts_with($sql, 'SELECT set_config') => 'set',
                str_starts_with($sql, 'CREATE TABLE `app`.`migrations_history`'), str_starts_with($sql, 'DO $$') => 'create',
                preg_match('~^INSERT INTO \S+history\W~', $sql) === 1 => "start in run {$values[5]}",
                preg_match('~^UPDATE \S+history\W SET statements_done~', $sql) === 1 => "advance {$values[0]}",
                preg_match('~^UPDATE \S+history\W SET state~', $sql) === 1 => rtrim("finish {$values[0]} {$values[1]} {$values[3]}"),
                str_starts_with($sql, 'SHOW WARNINGS') => 'warnings',
                str_starts_with($sql, 'SELECT t.table_name') => $asks ? 'tables' : null,
                str_starts_with($sql, 'SELECT '), str_starts_with($sql, 'USE ') => null,
                default => (string) preg_replace('~^INSERT INTO .(\w+)\W.+$~', 'INSERT $1', $sql),
            };

            if ($said !== null) {
                $ran[] = $said;
            }
        }

        return $ran;
    }

    /**
     * @param list<MigrationFile>|list<PlannedMigration> $migrations
     *
     * @return list<string>
     */
    private static function paths(array $migrations): array
    {
        return array_map(static fn (MigrationFile|PlannedMigration $migration): string => $migration instanceof MigrationFile ? $migration->path : $migration->file->path, $migrations);
    }
}
