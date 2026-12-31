<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Exception\ChangedPlanException;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\PlannedReversal;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Reach;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Reverter;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use WeakReference;

use function array_map;
use function array_slice;
use function explode;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_starts_with;

/**
 * Which migrations it undoes, in which order, and what it refuses. How each one runs is for the test of an
 * execution, and what the servers then keep is for the database group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(PlannedReversal::class)]
#[CoversClass(Reverter::class)]
final class ReverterTest extends TestCase
{
    /** A run of another session, as MariaDB shows it. */
    private const array HOLDER = [['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => null, 'statement' => null, 'seconds' => '0', 'waits' => 0]];

    /** What makes every migration here. */
    private const string UP = "yield new RawSql('SELECT 1');";

    private TemporaryFolder $folder;

    /** The server of the last one. */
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

    public function testItUndoesWhatWasAppliedTheLastOneFirst(): void
    {
        $reverter = $this->reverter([$this->applied('00_a'), $this->applied('01_b', 2), $this->applied('02_c', 2)]);

        $undone = $reverter->undo(Reach::All);

        $this->assertSame(['c', 'b', 'a'], self::names($undone));
        $this->assertSame([12, 11, 10], array_map(static fn (PlannedReversal $planned): int => $planned->attempt->id, $undone));
        // Each one in the run that applied it.
        $this->assertSame([
            'lock',
            'set', 'BEGIN', 'start c in run 2', 'INSERT undo_c', 'finish done 1', 'COMMIT',
            'set', 'BEGIN', 'start b in run 2', 'INSERT undo_b', 'finish done 1', 'COMMIT',
            'set', 'BEGIN', 'start a in run 1', 'INSERT undo_a', 'finish done 1', 'COMMIT',
            'release',
        ], $this->ran());
        $this->assertSame("20260101000002_c\n  Undone in N s.\n20260101000001_b\n  Undone in N s.\n20260101000000_a\n  Undone in N s.\n", $this->said());
    }

    public function testThePlanIsWhatItWouldUndoAndRunsNothing(): void
    {
        $reverter = $this->reverter(
            [$this->applied('00_a'), $this->applied('01_b'), $this->applied('02_c', down: "yield new RawSql('ALTER TABLE c FORCE');")],
            ['SELECT t.table_name' => [['name' => 'undo_b']], 'SELECT table_name AS name' => []]
        );

        $planned = $reverter->plan(Reach::All);

        $this->assertSame(['c', 'b', 'a'], self::names($planned));
        $this->assertSame(['ALTER TABLE c FORCE'], array_map(static fn (PreparedStatement $statement): string => $statement->sql, $planned[0]->reversal->statements()));
        // The second was recorded as one that can run in one, and writes to a table that has none.
        $this->assertSame([false, false, true], array_map(static fn (PlannedReversal $one): bool => $one->reversal->inTransaction, $planned));
        $this->assertSame([true, true, true], array_map(static fn (PlannedReversal $one): bool => $one->reversal->erases, $planned));
        $this->assertSame([[], ''], [$this->ran(), $this->said]);
    }

    /** @param list<string> $names of what it undoes, in that order */
    #[DataProvider('reaches')]
    public function testItGoesAsFarBackAsItIsTold(Reach|string $reach, array $names): void
    {
        $reverter = $this->reverter([
            $this->applied('01_a'),
            $this->applied('03_b'),
            // Late, so applied after one with a later version.
            $this->applied('02_c', 2),
            $this->applied('04_d', 4),
            $this->applied('05_e', 4),
            // It was not undone, so it is there still.
            $this->applied('06_f', 4, changes: ['direction' => 'down', 'state' => 'failed']),
            // Of these, nothing is there.
            $this->applied('07_g', 4, changes: ['direction' => 'down']),
            $this->applied('08_h', 5, changes: ['state' => 'failed']),
        ]);

        $this->assertSame($names, self::names($reverter->plan($reach instanceof Reach ? $reach : new Version("202601010000{$reach}"))));
    }

    /** @return iterable<string, array{Reach|string, list<string>}> */
    public static function reaches(): iterable
    {
        yield 'the last one' => [Reach::Last, ['f']];

        yield 'the last run' => [Reach::Batch, ['f', 'e', 'd']];

        yield 'all of them' => [Reach::All, ['f', 'e', 'd', 'c', 'b', 'a']];

        yield 'to the last one' => ['06', []];

        yield 'to one before it' => ['05', ['f']];

        yield 'to one that was late' => ['02', ['f', 'e', 'd']];

        yield 'to one before the late one' => ['03', ['f', 'e', 'd', 'c']];

        yield 'to the first' => ['01', ['f', 'e', 'd', 'c', 'b']];
    }

    public function testWithTheSameVersionInTwoModulesBothStay(): void
    {
        $reverter = $this->reverter([$this->applied('blog/00_a'), $this->applied('shop/00_b'), $this->applied('shop/01_c')]);

        $this->assertSame(['c'], self::names($reverter->plan(new Version('20260101000000'))));
    }

    /** @param array<string, string> $changes */
    #[TestWith([['version' => '20260101000001']])]
    #[TestWith([['direction' => 'down']])]
    #[TestWith([['state' => 'failed']])]
    public function testItGoesBackToNoMigrationThatIsNotApplied(array $changes): void
    {
        $reverter = $this->reverter([$this->applied('00_a', changes: $changes), $this->applied('02_b')]);

        foreach ([$reverter->plan(...), $reverter->undo(...)] as $run) {
            try {
                $run(new Version('20260101000000'));
                $this->fail('It undid something.');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('No migration 20260101000000 is applied, so nothing tells which ones ran after it. status shows the ones that are.', $error->getMessage());
            }
        }

        $this->assertSame([['lock', 'release'], ''], [$this->ran(), $this->said]);
    }

    public function testWithNothingAppliedThereIsNothingToUndo(): void
    {
        foreach (Reach::cases() as $reach) {
            foreach ([[], [$this->applied('00_a', changes: ['direction' => 'down'])]] as $rows) {
                $reverter = $this->reverter($rows);

                $this->assertSame([[], []], [$reverter->plan($reach), $reverter->undo($reach)]);
                $this->assertSame([['lock', 'release'], ''], [$this->ran(), $this->said]);
                $this->assertNotContains('tables', $this->ran(true), 'It asks for them only for a plan.');
            }
        }
    }

    /**
     * @param array<string, string> $changes
     * @param null|string           $now     the body of the `down()` of its file, or null when it has none
     * @param string                $why     what comes after its name
     */
    #[DataProvider('irreversible')]
    public function testOneThatNothingUndoesStopsAllOfThem(array $changes, ?string $now, string $why, string $up = self::UP): void
    {
        $this->folder->migration($up, 'migrations/20260101000001_b.php', down: $now);
        $reverter = $this->reverter([$this->applied('00_a'), $this->applied('01_b', down: null, changes: $changes), $this->applied('02_c')]);

        $this->assertRefused($reverter, $why);
    }

    /** @return iterable<string, array{0: array<string, string>, 1: ?string, 2: string, 3?: string}> */
    public static function irreversible(): iterable
    {
        $down = "yield new RawSql('SELECT 0');";
        $byHand = 'undo it by hand, and record that with resolve --rolled-back=20260101000001.';
        $none = "Nothing undoes 20260101000001_b. Write a down() in its file, and record it with resolve --applied=20260101000001. Or {$byHand}";

        yield 'its file gives nothing either' => [[], null, $none];

        yield 'its file gives that now' => [[], $down, 'Nothing was recorded to undo 20260101000001_b, and its file gives that now. resolve takes --applied=20260101000001, and records it.'];

        yield 'its file gives other SQL to apply it too' => [[], $down, $none, "yield new RawSql('SELECT 2');"];

        yield 'its file cannot be rendered' => [[], 'yield 1;', $none];

        yield 'the database is older than it' => [['flags' => '["NoDrop off","baseline"]'], $down, "Nothing undoes 20260101000001_b, since baseline recorded it: the database is older than it. If it has to go, {$byHand}"];
    }

    /** What is wrong with the files is no reason, as what runs is not of them. */
    public function testItNeedsNoFile(): void
    {
        $this->folder->migration(self::UP, 'migrations/20260101000000_a.php');
        $this->folder->write('migrations/a file that is none.php');

        $reverter = $this->reverter([$this->applied('00_a'), $this->applied('01_b')]);

        $this->assertSame(['b', 'a'], self::names($reverter->undo(Reach::All)));

        $reverter = $this->reverter([$this->applied('00_a', down: null)]);

        $this->assertRefused($reverter, 'Nothing undoes 20260101000000_a. Write a down() in its file, and record it with resolve --applied=20260101000000. Or undo it by hand, and record that with resolve --rolled-back=20260101000000.');
    }

    public function testItSaysEveryReasonAtOnce(): void
    {
        $reverter = $this->reverter([$this->applied('00_a', down: null), $this->applied('01_b'), $this->applied('blog/02_c', changes: ['flags' => '["baseline"]', 'down_sql' => null])]);

        $this->assertRefused(
            $reverter,
            "Nothing undoes blog/20260101000002_c, since baseline recorded it: the database is older than it. If it has to go, undo it by hand, and record that with resolve --rolled-back=blog/20260101000002.\n\n"
            . 'Nothing undoes 20260101000000_a. Write a down() in its file, and record it with resolve --applied=20260101000000. Or undo it by hand, and record that with resolve --rolled-back=20260101000000.'
        );
    }

    /**
     * @param null|Closure(Policy): Policy $policy
     */
    #[DataProvider('halfway')]
    public function testBeforeOneThatStoppedIsSettledNothingIsUndone(string $direction, ?Closure $policy, string $how): void
    {
        $reverter = $this->reverter([
            // Which ones they are, nobody knows yet. So nothing is said of this one.
            $this->applied('00_a', down: null),
            $this->applied('blog/01_b', changes: ['direction' => $direction, 'state' => 'running', 'statements_done' => 0]),
            $this->applied('02_c', changes: ['state' => 'stopped', 'error_code' => '1050', 'statements_total' => 3]),
        ], policy: $policy);

        $this->assertRefused(
            $reverter,
            "blog/20260101000001_b stopped halfway{$how}: it began at 2026-12-26 14:18 UTC, and nothing says that it ended. It ran 0 of 1 statements, and the next one can have run too. Until someone settles it with resolve, no migration runs.\n\n"
            . '20260101000002_c stopped halfway: it failed with the error 1050. It ran 1 of 3 statements, and the next one can have left something. Until someone settles it with resolve, no migration runs.',
            $policy === null ? ['lock', 'release'] : []
        );
    }

    /** @return iterable<string, array{string, null|Closure(Policy): Policy, string}> */
    public static function halfway(): iterable
    {
        yield 'while it was applied' => ['up', null, ''];

        yield 'while it was undone' => ['down', null, ', while it was undone'];

        yield 'with no lock' => ['up', static fn (Policy $policy): Policy => $policy->turnOff(Rule::OneRun), ', or a run is at it still, which nothing tells with Rule::OneRun off'];
    }

    /**
     * It is the last one that ran, and is there as far as its first steps.
     *
     * @param array<string, string> $changes
     */
    #[DataProvider('partial')]
    public function testInDevelopmentWhatRanOfOneThatStoppedIsUndoneAsTheRestIs(array $changes): void
    {
        $rows = [$this->applied('00_a'), $this->applied('01_b', 2), $this->applied('02_c', 2, changes: $changes)];

        $names = static fn (Reverter $reverter, Reach|string $reach): array => self::names($reverter->plan($reach instanceof Reach ? $reach : new Version("202601010000{$reach}")));
        $this->assertSame(
            [['c'], ['c', 'b'], ['c', 'b', 'a'], ['c'], ['c', 'b']],
            array_map(fn (Reach|string $reach): array => $names($this->reverter($rows), $reach), [Reach::Last, Reach::Batch, Reach::All, '01', '00'])
        );

        $this->assertSame(['c', 'b', 'a'], self::names($this->reverter($rows)->undo(Reach::All)));
        $this->assertSame(['start c in run 2', 'INSERT undo_c', 'finish done 1'], array_slice($this->ran(), 3, 3));
        // So that it stays what it is when this fails.
        $this->assertSame(['["RightDatabase off","between steps"]', '["RightDatabase off"]', '["RightDatabase off"]'], $this->flags());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function partial(): iterable
    {
        yield 'it stopped' => [['state' => 'stopped', 'flags' => '["between steps"]']];

        yield 'nothing of that was undone' => [['direction' => 'down', 'state' => 'failed', 'flags' => '["NoDrop off","between steps"]']];
    }

    /** What is not there whole cannot be what stays. */
    public function testItDoesNotGoBackToOneThatIsThereInPart(): void
    {
        $reverter = $this->reverter([$this->applied('00_a'), $this->applied('01_b', changes: ['state' => 'stopped', 'flags' => '["between steps"]'])]);

        $this->expectExceptionObject(new InvalidArgumentException('No migration 20260101000001 is applied, so nothing tells which ones ran after it. status shows the ones that are.'));

        $reverter->plan(new Version('20260101000001'));
    }

    public function testInProductionAPersonSettlesWhatStoppedBetweenTwoSteps(): void
    {
        $rows = [$this->applied('00_a', down: 'return [];', changes: ['state' => 'stopped', 'statements_total' => 2, 'flags' => '["between steps"]'])];

        foreach ([static fn (Policy $policy): Policy => $policy, static fn (Policy $policy): Policy => $policy->turnOff(Rule::NoDrop)] as $policy) {
            $this->assertRefused(
                $this->reverter($rows, policy: $policy),
                '20260101000000_a stopped halfway: it failed. It ran 1 of 2 statements, and the next one left nothing. Until someone settles it with resolve, no migration runs.'
            );
        }
    }

    /** The one that it can undo is no reason. */
    public function testInDevelopmentOnlyWhatItCannotUndoStopsIt(): void
    {
        $reverter = $this->reverter([
            $this->applied('00_a', changes: ['state' => 'stopped', 'flags' => '["between steps"]']),
            $this->applied('01_b', changes: ['direction' => 'down', 'state' => 'stopped', 'statements_total' => 2, 'flags' => '["between steps"]']),
        ]);

        $this->assertRefused($reverter, '20260101000001_b stopped halfway, while it was undone: it failed. It ran 1 of 2 statements, and the next one can have left something. Until someone settles it with resolve, no migration runs.');
    }

    /** What undoes only some of its steps is never what a file gives. */
    public function testOfOneThatStoppedItsFileIsNoReasonToWarn(): void
    {
        $this->folder->migration(self::UP, 'migrations/20260101000000_a.php', down: "yield new RawSql('SELECT 3');");

        $this->reverter([$this->applied('00_a', changes: ['state' => 'stopped', 'flags' => '["between steps"]'])])->undo();

        $this->assertSame("20260101000000_a\n  Undone in N s.\n", $this->said());
    }

    /**
     * @param Closure(Policy): Policy $policy
     * @param string                  $down    the body of the `down()` of the first of two. The other erases nothing
     * @param null|string             $refused the environment where it is refused, or null when it is not
     */
    #[DataProvider('erasing')]
    public function testInProductionWhatCanEraseDataIsRefused(Closure $policy, string $down, ?string $refused): void
    {
        $reverter = $this->reverter([$this->applied('00_a', down: $down), $this->applied('01_b', down: 'return [];')], policy: $policy);

        if ($refused === null) {
            $this->assertSame(['b', 'a'], self::names($reverter->undo(Reach::All)));
        } else {
            $this->assertRefused($reverter, "What undoes 20260101000000_a can erase data. The policy file does not say that {$refused} is for development, so that takes Rule::NoDrop off there.");
        }
    }

    /** @return iterable<string, array{Closure(Policy): Policy, string, ?string}> */
    public static function erasing(): iterable
    {
        $production = static fn (Policy $policy): Policy => $policy->development('local');
        $drop = "yield new RawSql('DROP TABLE a');";

        yield 'in production' => [$production, $drop, 'test'];

        yield 'where the rule is off somewhere else' => [static fn (Policy $policy): Policy => $policy->development('local')->turnOffIn('local', Rule::NoDrop), $drop, 'test'];

        yield 'where the rule is off' => [static fn (Policy $policy): Policy => $policy->development('local')->turnOffIn('test', Rule::NoDrop), $drop, null];

        yield 'where another rule is off' => [static fn (Policy $policy): Policy => $policy->development('local')->turnOffIn('test', Rule::StrictMode), $drop, 'test'];

        yield 'in development' => [static fn (Policy $policy): Policy => $policy->development('local', 'test'), $drop, null];

        yield 'what erases nothing, in production' => [$production, "yield Table::alter('a')->addColumn(Column::create('b', DataType::Int));", null];
    }

    /**
     * @param string      $up   the body of the `up()` of its file now
     * @param null|string $down the same, of its `down()`, or null when it has none
     */
    #[DataProvider('others')]
    public function testItWarnsWhenItsFileGivesSomethingElseToUndoItNow(string $up, ?string $down, bool $isWarned): void
    {
        $this->folder->migration($up, 'migrations/20260101000000_a.php', down: $down);
        $rows = [$this->applied('00_a', down: "yield new RawSql('SELECT 2');"), $this->applied('01_b')];
        $warning = $isWarned
            ? "warning: 20260101000000_a has something else in its file to undo it now, and what was recorded when it was applied is what runs. resolve takes --applied=20260101000000, and records what the file gives.\n\n"
            : '';

        $shown = ($reverter = $this->reverter($rows))->plan(Reach::All);
        $this->assertSame($warning, $this->said);

        // The one who said yes saw it with the question.
        $this->said = '';
        $reverter->undo(Reach::All, $shown);
        $this->assertSame($done = "20260101000001_b\n  Undone in N s.\n20260101000000_a\n  Undone in N s.\n", $this->said());

        $this->reverter($rows)->undo(Reach::All);
        $this->assertSame($warning . $done, $this->said());
        $this->assertContains('SELECT 2', $this->ran());
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function others(): iterable
    {
        yield 'something else' => [self::UP, "yield new RawSql('SELECT 3');", true];

        yield 'the same' => [self::UP . ' // Again.', "yield new RawSql('SELECT 2');", false];

        yield 'nothing' => [self::UP, null, false];

        yield 'what cannot be rendered' => [self::UP, 'yield 1;', false];

        yield 'other SQL to apply it too' => ["yield new RawSql('SELECT 4');", "yield new RawSql('SELECT 3');", false];
    }

    /** What ran is there still, so what undoes it can be written after the project accepted the other. */
    public function testOneWithOtherSqlAcceptedCanHaveSomethingElseToUndoItToo(): void
    {
        $row = $this->applied('01_b', down: null);
        $file = $this->folder->migration("yield new RawSql('SELECT 1 NULL');", 'migrations/20260101000001_b.php', down: "yield new RawSql('SELECT 0');");
        $now = RecordedMigration::fromPlan(new PlannedMigration($file, new Target(new MariaDbDialect('12.3.4'))))->checksum;

        $this->assertRefused($this->reverter([$row]), 'Nothing undoes 20260101000001_b. Write a down() in its file, and record it with resolve --applied=20260101000001. Or undo it by hand, and record that with resolve --rolled-back=20260101000001.');

        $accepting = $this->folder->accepting((string) $row['checksum'], $now, "->targets('12.3')->folders('migrations')->turnOff(Rak200\\Migrations\\Rule::RightDatabase)->development('test')");

        $this->assertRefused($this->reverter([$row], policy: static fn (): Policy => $accepting), 'Nothing was recorded to undo 20260101000001_b, and its file gives that now. resolve takes --applied=20260101000001, and records it.');
    }

    /** With the rule off, a server cuts a value that does not fit, so the same `down()` can erase data. */
    public function testWhetherTheServerIsStrictIsAPartOfWhatTheFileGives(): void
    {
        $column = "Column::create('note', DataType::Int)";
        $down = "yield Table::alter('users')->modifyColumn({$column}->nullable(false), {$column});";
        $this->folder->migration(self::UP, 'migrations/20260101000000_a.php', down: $down);
        $rows = [$this->applied('00_a', down: $down)];

        $this->reverter($rows)->plan();
        $this->assertSame('', $this->said);

        $this->reverter($rows, policy: static fn (Policy $policy): Policy => $policy->development('test')->turnOff(Rule::StrictMode))->plan();
        $this->assertStringStartsWith('warning: 20260101000000_a has something else in its file to undo it now', $this->said);
    }

    public function testWhileARunGoesOnNothingIsUndone(): void
    {
        $answers = ['SELECT l.' => self::HOLDER, 'SELECT GET_LOCK' => 0];

        foreach ([$this->reverter([$this->applied('00_a')], $answers)->plan(...), $this->reverter([$this->applied('00_a')], $answers)->undo(...)] as $run) {
            try {
                $run();
                $this->fail('There were two.');
            } catch (BusyException $error) {
                $this->assertSame('Another run is going on in db-1/app, so nothing was undone. It is of deployer, in session 61.', $error->getMessage());
            }
        }

        // The lock is not its own, so it frees none.
        $this->assertSame(['lock'], $this->ran());
    }

    /** What another run did before that is in it. */
    public function testItLooksOnlyOnceItHasTheLock(): void
    {
        $rows = [$this->applied('00_a'), $this->applied('01_b')];
        $reverter = $this->reverter(fn (): array => $this->ran() === ['lock'] ? $rows : [$rows[0]]);

        $this->assertSame(['b'], self::names($reverter->undo()));
    }

    /**
     * @param Closure(self): list<array<string, null|int|string>> $rows    what the history has once a person said yes
     * @param array<string, Answer>                               $answers
     */
    #[DataProvider('changes')]
    public function testWhenItIsNotWhatWasShownNothingIsUndone(Closure $rows, array $answers = []): void
    {
        $shown = $this->reverter([$this->applied('00_a'), $this->applied('01_b')])->plan(Reach::All);

        try {
            $this->reverter($rows($this), $answers)->undo(Reach::All, $shown);
            $this->fail('It undid something that nobody was shown.');
        } catch (ChangedPlanException $error) {
            $this->assertSame('What would be undone is not what was shown any more, so nothing was undone. Another run ended meanwhile.', $error->getMessage());
        }

        $this->assertSame([['lock', 'release'], ''], [$this->ran(), $this->said]);
    }

    /** @return iterable<string, array{0: Closure(self): list<array<string, null|int|string>>, 1?: array<string, Answer>}> */
    public static function changes(): iterable
    {
        yield 'one more' => [static fn (self $test): array => [$test->applied('00_a'), $test->applied('01_b'), $test->applied('02_c')]];

        yield 'one less' => [static fn (self $test): array => [$test->applied('00_a')]];

        yield 'one was undone, and applied again' => [static fn (self $test): array => [$test->applied('00_a'), $test->applied('01_b', changes: ['id' => 13])]];

        yield 'something else undoes one' => [static fn (self $test): array => [$test->applied('00_a'), $test->applied('01_b', down: "yield new RawSql('SELECT 0');")]];

        yield 'outside a transaction' => [static fn (self $test): array => [$test->applied('00_a'), $test->applied('01_b')], ['SELECT t.table_name' => [['name' => 'undo_b']], 'SELECT table_name AS name' => []]];
    }

    /** All of it, while a person read. */
    public function testWhatSomeoneElseUndidMeanwhileIsNoReasonToFail(): void
    {
        $shown = $this->reverter([$this->applied('00_a')])->plan();

        $this->assertSame([], $this->reverter([$this->applied('00_a', changes: ['direction' => 'down'])])->undo(shown: $shown));
        $this->assertSame([['lock', 'release'], ''], [$this->ran(), $this->said]);
    }

    /** What comes after it can need what it was going to undo. */
    public function testTheFirstOneThatFailsEndsIt(): void
    {
        $reverter = $this->reverter(
            [$this->applied('00_a'), $this->applied('01_b'), $this->applied('02_c')],
            ['INSERT INTO `undo_b`' => FakePdo::error('42S02', 1146)]
        );

        try {
            $reverter->undo(Reach::All);
            $this->fail('It did not fail.');
        } catch (FailedMigrationException $error) {
            $this->assertStringStartsWith("20260101000001_b, step 1 of what undoes it: It failed, and nothing was undone.\n", $error->getMessage());
        }

        $this->assertSame([
            'lock',
            'set', 'BEGIN', 'start c in run 1', 'INSERT undo_c', 'finish done 1', 'COMMIT',
            'set', 'BEGIN', 'start b in run 1', 'INSERT undo_b', 'ROLLBACK', 'warnings', 'BEGIN', 'start b in run 1', 'finish failed 0', 'COMMIT',
            'release',
        ], $this->ran());
        $this->assertSame("20260101000002_c\n  Undone in N s.\n20260101000001_b\n", $this->said());
    }

    public function testItSaysWhatItRunsAgainSinceItWaitedForALock(): void
    {
        $this->reverter([$this->applied('00_a')], ['INSERT INTO `undo_a`' => FakePdo::series(FakePdo::error('HY000', 1205), 1)])->undo();

        $this->assertSame([1], $this->pauses);
        $this->assertSame("20260101000000_a\n  Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n  Undone in N s.\n", $this->said());
    }

    /** In a process that goes on, such as one that runs tests. */
    public function testItsConnectionIsNotKeptAfterItsLastUse(): void
    {
        $reverter = $this->reverter([$this->applied('00_a')]);
        $reverter->undo();
        $pdo = WeakReference::create($this->pdo);

        unset($reverter, $this->pdo);

        $this->assertNull($pdo->get());
    }

    public function testItCanSayNothing(): void
    {
        $this->reverter([$this->applied('00_a')]);

        $undone = new Reverter(new Database(new Connection($this->pdo, 'test'), $policy = $this->policy()->development('test')), $policy)->undo();

        $this->assertCount(1, $undone);
        $this->assertContains('finish done 1', $this->ran());
    }

    /**
     * Asserts that it plans nothing and undoes nothing, for the same reasons.
     *
     * @param list<string> $ran
     */
    private function assertRefused(Reverter $reverter, string $why, array $ran = ['lock', 'release']): void
    {
        foreach ([$reverter->plan(...), $reverter->undo(...)] as $run) {
            try {
                $run(Reach::All);
                $this->fail('It was taken.');
            } catch (RefusedException $error) {
                $this->assertSame("Nothing was undone:\n\n{$why}", $error->getMessage());
            }
        }

        $this->assertSame([$ran, ''], [$this->ran(), $this->said]);
    }

    /**
     * What the history has of a migration that was applied. Its file is not one of the project.
     *
     * @param string                         $name    the last two digits of its version and its name, after its module when it has one
     * @param null|string                    $down    the body of its `down()`, or null when it has none
     * @param array<string, null|int|string> $changes
     *
     * @return array<string, null|int|string>
     */
    private function applied(string $name, int $batch = 1, ?string $down = '', array $changes = []): array
    {
        [$name, $module] = [...array_reverse(explode('/', $name)), null];
        [$number, $letter] = explode('_', (string) $name);
        // Both servers can run it in a transaction.
        $down = $down === '' ? "yield Insert::create()->into('undo_{$letter}')->columns('id')->values(1);" : $down;
        $file = new MigrationFile($this->folder->migration(self::UP, "then/202601010000{$name}.php", down: $down)->path, $module);
        $planned = new PlannedMigration($file, new Target(new MariaDbDialect('12.3.4')));
        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());

        return $changes + [
            'id' => 10 + (int) $number,
            'module' => $module,
            'version' => $file->version->value,
            'name' => $file->name,
            'direction' => 'up',
            'state' => 'done',
            'batch' => $batch,
            'checksum' => $recorded->checksum,
            'file_checksum' => $recorded->fileChecksum,
            'dialect' => 'mariadb',
            'dialect_version' => '12.3.4',
            'sql' => $recorded->sql,
            'down_sql' => $recorded->downSql,
            'sql_builder_version' => $recorded->release,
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
        return Policy::create()->targets('12.3')->folders("{$this->folder->path}/migrations")->turnOff(Rule::RightDatabase);
    }

    /**
     * One on a database that is for development, unless a policy is given.
     *
     * @param Closure(): Answer|list<array<string, null|int|string>> $rows    what the history has, or what it has each time it is read
     * @param array<string, Answer|Closure(): Answer>                $answers
     * @param null|Closure(Policy): Policy                           $policy
     */
    private function reverter(array|Closure $rows, array $answers = [], ?Closure $policy = null): Reverter
    {
        $this->said = '';
        $this->pauses = [];
        $this->pdo = new FakePdo('mysql', '12.3.4-MariaDB', $answers + [
            'SELECT CONCAT(' => 'db-1/app',
            'SELECT l.' => [],
            'SELECT GET_LOCK' => 1,
            'SELECT table_comment' => 'rak200/migrations, format 1',
            'SELECT h.*' => $rows,
            'SELECT t.table_name' => [],
            'INSERT INTO `app`.`migrations_history`' => 7,
            'UPDATE `app`.`migrations_history`' => 1,
            'SHOW WARNINGS' => [],
        ]);
        $policy = $policy === null ? $this->policy()->development('test') : $policy($this->policy());
        $database = new Database(new Connection($this->pdo, 'test'), $policy);
        $this->pdo->ran = [];

        return new Reverter($database, $policy, function (string $text): void {
            $this->said .= $text;
        }, function (int $seconds): void {
            $this->pauses[] = $seconds;
        });
    }

    /**
     * @param list<PlannedReversal> $reversals
     *
     * @return list<string>
     */
    private static function names(array $reversals): array
    {
        return array_map(static fn (PlannedReversal $planned): string => $planned->attempt->name, $reversals);
    }

    /** @return list<null|int|string> the flags of each attempt that it added */
    private function flags(): array
    {
        $flags = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            if (str_starts_with($sql, 'INSERT INTO `app`.`migrations_history`')) {
                $flags[] = $values[19];
            }
        }

        return $flags;
    }

    /** What it said, with a letter in the place of each time. */
    private function said(): string
    {
        return (string) preg_replace('~Undone in \d+\.\d s~', 'Undone in N s', $this->said);
    }

    /**
     * What ran on the server but for what it only asks, in short where it is not of a migration.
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
                str_starts_with($sql, 'SELECT GET_LOCK') => 'lock',
                str_starts_with($sql, 'SELECT RELEASE_LOCK') => 'release',
                str_starts_with($sql, 'SET NAMES') => 'set',
                str_starts_with($sql, 'INSERT INTO `app`.`migrations_history`') => "start {$values[2]} in run {$values[5]}",
                preg_match('~^UPDATE \S+history\W SET statements_done~', $sql) === 1 => "advance {$values[0]}",
                preg_match('~^UPDATE \S+history\W SET state~', $sql) === 1 => rtrim("finish {$values[0]} {$values[1]}"),
                str_starts_with($sql, 'SHOW WARNINGS') => 'warnings',
                str_starts_with($sql, 'SELECT t.table_name') => $asks ? 'tables' : null,
                preg_match('~^SELECT \d$~D', $sql) === 1 => $sql,
                str_starts_with($sql, 'SELECT '), str_starts_with($sql, 'USE ') => null,
                default => (string) preg_replace('~^INSERT INTO .(\w+)\W.+$~', 'INSERT $1', $sql),
            };

            if ($said !== null) {
                $ran[] = $said;
            }
        }

        return $ran;
    }
}
