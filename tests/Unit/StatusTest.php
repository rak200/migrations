<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Acceptances;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Direction;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\MigrationStatus;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\RecordedSql;
use Rak200\Migrations\Rule;
use Rak200\Migrations\State;
use Rak200\Migrations\Status;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;

use function array_filter;
use function array_map;
use function count;
use function str_contains;
use function str_starts_with;

/**
 * What it makes of the files and of the history. That it reads them right on the servers is for the
 * database group to prove.
 *
 * @phpstan-import-type Answer from FakePdo
 *
 * @internal
 */
#[CoversClass(Status::class)]
final class StatusTest extends TestCase
{
    private const string OLDER_TABLES = 'The database has tables, and no history of what made them, so nothing says which of these migrations it has already. baseline records that: --to= takes the version of the last one that it has, or none.';

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    public function testWithNoMigrationThereIsNothingToSay(): void
    {
        foreach ([null, self::OLDER_TABLES] as $doubt) {
            $status = new Status(self::target(), [], [], doubt: $doubt);

            $this->assertSame([[], [], [], false], [$status->migrations, $status->errors, $status->warnings, $status->isBusy]);
            $this->assertSame([[], true], [$status->pending(), $status->isDone()]);
        }
    }

    public function testItSaysWhatRanAndWhatIsPending(): void
    {
        $first = $this->file(0, 'a');
        $second = $this->file(1, 'b');
        $ran = self::ran($first);

        $status = new Status(self::target(), [$first, $second], [$ran]);

        $this->assertSame(['applied 20260101000000_a', 'pending 20260101000001_b'], self::standings($status));
        $this->assertSame([[], []], [$status->errors, $status->warnings]);
        $this->assertSame([$first, $ran, null], [$status->migrations[0]->file, $status->migrations[0]->attempt, $status->migrations[0]->error]);
        $this->assertSame([$second, null, null], [$status->migrations[1]->file, $status->migrations[1]->attempt, $status->migrations[1]->error]);
    }

    public function testTheyComeByVersionAndThenByModule(): void
    {
        $files = [$this->file(3, 'a'), $this->file(2, 'b', 'shop'), $this->file(2, 'c', 'blog'), $this->file(0, 'd', 'shop')];

        $status = new Status(self::target(), $files, [self::ran($this->file(2, 'e')), self::ran($files[3]), self::ran($this->file(1, 'f', 'wiki'))]);

        $this->assertSame([
            'applied shop/20260101000000_d',
            'missing wiki/20260101000001_f',
            'missing 20260101000002_e',
            'pending blog/20260101000002_c',
            'pending shop/20260101000002_b',
            'pending 20260101000003_a',
        ], self::standings($status));
    }

    public function testOneIsLateWhenALaterVersionRan(): void
    {
        $late = $this->file(1, 'late', 'blog');
        $same = $this->file(2, 'same', 'blog');
        $files = [$this->file(0, 'a'), $late, $same];

        // The one that ran last is of another module, and has no file.
        $status = new Status(self::target(), $files, [self::ran($this->file(2, 'newest', 'shop')), self::ran($files[0])]);

        $this->assertSame(['applied 20260101000000_a', 'late blog/20260101000001_late', 'pending blog/20260101000002_same', 'missing shop/20260101000002_newest'], self::standings($status));
        $this->assertSame(
            ["{$late->path} is late: shop/20260101000002_newest ran already, and has a later version. If it ran on no database yet, give its file a version of now. If it can run after that one, migrate takes --allow-out-of-order=20260101000001."],
            $status->errors
        );
    }

    public function testALateOneThatIsNamedCanRunAndIsStillLate(): void
    {
        $sql = 'yield 1;';
        $files = [$this->file(1, 'late', 'blog'), $this->file(1, 'late', 'shop', $sql), $this->file(2, 'later')];

        // By its version, as it is typed, and that names both.
        $status = new Status(self::target(), $files, [self::ran($this->file(3, 'newest'))], late: [new Version('20260101000001'), new Version('20250101000000')]);

        $this->assertSame(['late blog/20260101000001_late', 'late shop/20260101000001_late', 'late 20260101000002_later', 'missing 20260101000003_newest'], self::standings($status));
        $this->assertCount(2, $status->errors);
        $this->assertSame("{$files[1]->path}, step 1: A step is a builder of a statement, or a RawSql, and this is int.", $status->errors[0]);
        $this->assertStringStartsWith("{$files[2]->path} is late: ", $status->errors[1]);
        $this->assertSame([null, $files], [$status->migrations[0]->error, $status->pending()]);
    }

    /** @param Closure(self): Status $status */
    #[DataProvider('ends')]
    public function testItIsDoneWhenNothingOfThisCodeIsLeft(Closure $status, bool $isDone): void
    {
        $this->assertSame($isDone, $status($this)->isDone());
    }

    /** @return iterable<string, array{Closure(self): Status, bool}> */
    public static function ends(): iterable
    {
        yield 'all ran' => [static fn (self $test): Status => new Status(self::target(), [$file = $test->file(0, 'a')], [self::ran($file)]), true];

        yield 'one of them has no file' => [static fn (self $test): Status => new Status(self::target(), [], [self::ran($test->file(0, 'a'))]), true];

        yield 'one is pending' => [static fn (self $test): Status => new Status(self::target(), [$test->file(1, 'b')], [self::ran($test->file(0, 'a'))]), false];

        yield 'one is late, and can run' => [static fn (self $test): Status => new Status(self::target(), [$test->file(0, 'a')], [self::ran($test->file(1, 'b'))], late: [new Version('20260101000000')]), false];

        yield 'one was edited' => [static fn (self $test): Status => new Status(self::target(), [$file = $test->file(0, 'a')], [self::ran($file, recorded: self::recorded($test->file(1, 'b')))]), false];

        yield 'a run is at one of these' => [static fn (self $test): Status => new Status(self::target(), [$file = $test->file(0, 'a')], [self::ran($file, State::Running)], isBusy: true), false];

        yield 'a run is at one that this code does not have' => [static fn (self $test): Status => new Status(self::target(), [], [self::ran($test->file(0, 'a'), State::Running)], isBusy: true), true];

        yield 'that one was cut short' => [static fn (self $test): Status => new Status(self::target(), [], [self::ran($test->file(0, 'a'), State::Running)]), false];
    }

    public function testThePendingOnesAreTheFilesThatWouldRun(): void
    {
        $sql = "yield new RawSql('SELECT 1');";
        $files = [$this->file(4, 'pending'), $this->file(3, 'new', null, $sql), $this->file(0, 'ran'), $this->file(2, 'late'), $this->file(1, 'failed')];

        $status = new Status(self::target(), $files, [self::ran($files[2]), self::ran($files[4], State::Failed), self::ran($this->file(3, 'old', 'blog', $sql)), self::ran($this->file(2, 'gone', 'blog'))]);

        $this->assertSame(['applied', 'late', 'late', 'missing', 'renamed', 'missing', 'pending'], array_map(static fn (MigrationStatus $migration): string => $migration->standing->value, $status->migrations));
        $this->assertSame([$files[4], $files[3], $files[1], $files[0]], $status->pending());
    }

    public function testAVersionThatWasUndoneOrFailedMakesNoneLate(): void
    {
        $file = $this->file(0, 'a');

        $status = new Status(self::target(), [$file], [self::ran($this->file(1, 'b'), State::Done, Direction::Down), self::ran($this->file(2, 'c'), State::Failed)]);

        // Of these two nothing is there, and there is nothing that could run.
        $this->assertSame(['pending 20260101000000_a'], self::standings($status));
        $this->assertSame([[], []], [$status->errors, $status->warnings]);
    }

    public function testAFileThatGivesTheSqlOfAMissingOneWasRenamed(): void
    {
        $sql = "yield new RawSql('SELECT 1');";
        $old = self::ran($this->file(1, 'old', 'blog', $sql));
        $other = self::ran($this->file(0, 'other'));
        // It was edited too, in a way that changes no SQL. And one that repeats it is only that.
        $new = $this->file(2, 'new', 'blog', "// Renamed.\n{$sql}");
        $twin = $this->file(3, 'twin', 'blog', $sql);

        $status = new Status(self::target(), [$new, $twin], [$other, $old]);

        $this->assertSame(['missing 20260101000000_other', 'missing blog/20260101000001_old', 'renamed blog/20260101000002_new', 'pending blog/20260101000003_twin'], self::standings($status));
        $this->assertSame(
            ["{$new->path} gives the SQL of blog/20260101000001_old, which ran, and has no file any more. Under another name it would run again. Give the file that name back. If the new one is meant, resolve takes --applied=blog/20260101000002."],
            $status->errors
        );
        $this->assertSame([self::missing('20260101000000_other')], $status->warnings);
    }

    public function testARenamedOneIsNotCalledLate(): void
    {
        $sql = "yield new RawSql('SELECT 1');";

        $status = new Status(self::target(), [$this->file(0, 'new', null, $sql)], [self::ran($this->file(1, 'old', null, $sql))]);

        $this->assertSame(['renamed 20260101000000_new', 'missing 20260101000001_old'], self::standings($status));
        $this->assertCount(1, $status->errors);
    }

    public function testOnesThatGiveNoSqlAreNotTakenForOneAnother(): void
    {
        $status = new Status(self::target(), [$this->file(1, 'new', null, 'return [];')], [self::ran($this->file(0, 'old', null, 'return [];'))]);

        $this->assertSame(['missing 20260101000000_old', 'pending 20260101000001_new'], self::standings($status));
        $this->assertSame([], $status->errors);
    }

    public function testARenamedOneIsRenderedForTheServerItRanOn(): void
    {
        $sql = "yield new RawSql(\"SELECT '{\$dialect->version}'\");";
        $then = new Target(new MariaDbDialect('12.3.1'));
        $old = [
            self::ran($this->file(0, 'x')),
            self::ran($this->file(1, 'y'), target: $then),
            self::ran($this->file(2, 'old', null, $sql), target: $then),
        ];

        $status = new Status(self::target(), [$this->file(3, 'new', null, $sql)], $old);

        $this->assertSame('renamed 20260101000003_new', self::standings($status)[3]);
    }

    public function testAFileIsRenderedOnceForEachServer(): void
    {
        $file = $this->file(9, 'new', null, "\$GLOBALS['rendered'][] = \$dialect->version; yield new RawSql('SELECT 9');");
        $old = [];

        foreach (['12.3.1', '12.3.1', '12.3.2', '12.3.1'] as $number => $version) {
            $old[] = self::ran($this->file($number, 'old'), target: new Target(new MariaDbDialect($version)));
        }

        $GLOBALS['rendered'] = [];
        new Status(self::target(), [$file], $old);
        $rendered = $GLOBALS['rendered'];
        unset($GLOBALS['rendered']);

        // The last is for the plan.
        $this->assertSame(['12.3.1', '12.3.2', '12.3.4'], $rendered);
    }

    public function testAnEditStopsARunAndSaysTheWayOut(): void
    {
        $file = $this->file(0, 'a', null, "yield new RawSql('SELECT 1');");
        $ran = self::ran($file);
        $file = $this->file(0, 'a', null, "yield new RawSql('SELECT 2');");

        $status = new Status(self::target(), [$file], [$ran]);

        $this->assertSame(['edited 20260101000000_a'], self::standings($status));
        $this->assertEquals($ran->recorded->compare($file), $status->migrations[0]->difference);
        $this->assertSame([<<<TEXT
            {$file->path} gives other SQL than what ran. It was edited since.

            Where they differ, this ran:

            SELECT 1;

            Where they differ, it gives this now:

            SELECT 2;

            Undo the edit, and write the change in a new migration.
            TEXT], $status->errors);
    }

    /** @param string $body what its file gives now */
    #[DataProvider('waysOut')]
    public function testItSaysTheWayOutOfEachDifference(bool $isEdited, ?string $release, string $body, bool $isProduction, string $standing, string $way): void
    {
        $file = $this->file(0, 'a', 'blog', $body);
        $then = self::recorded($this->file(1, 'then', null, "yield new RawSql('SELECT 1');"));
        $ran = self::ran($file, recorded: new RecordedMigration($then->target, $then->checksum, $isEdited ? 'another' : $file->checksum(), $then->sql, release: $release === 'installed' ? RecordedSql::release() : $release));

        $status = new Status(self::target(), [$file], [$ran], isProduction: $isProduction);

        $this->assertSame(["{$standing} blog/20260101000000_a"], self::standings($status));
        $this->assertSame(["{$status->migrations[0]->difference}\n\n{$way}"], $status->errors);
        $this->assertSame($status->errors[0], $status->migrations[0]->error);
        $this->assertFalse($status->isDone());
    }

    /** @return iterable<string, array{bool, ?string, string, bool, string, string}> */
    public static function waysOut(): iterable
    {
        $other = "yield new RawSql('SELECT 2');";
        $undo = 'Undo the edit, and write the change in a new migration.';
        $down = ' Or undo the migration with down, and apply it again.';
        $format = ' If the edit changes no SQL, such as a comment, undo it, type accept, and make it again.';

        yield 'edited' => [true, 'installed', $other, true, 'edited', $undo];

        yield 'edited, in development' => [true, 'installed', $other, false, 'edited', $undo . $down];

        yield 'edited, and with another release' => [true, '0.20.0', $other, true, 'edited', $undo . $format];

        yield 'edited, and with another release, in development' => [true, '0.20.0', $other, false, 'edited', $undo . $down . $format];

        yield 'edited, and not rendered' => [true, 'installed', 'yield 1;', true, 'edited', $undo];

        foreach (['installed', '0.20.0'] as $release) {
            yield "not rendered, {$release}" => [false, $release, 'yield 1;', false, 'changed', 'Correct that, or make the file of the migration give what ran, such as with a RawSql.'];
        }

        foreach (['0.20.0', null] as $release) {
            yield 'with another release, ' . ($release ?? 'unknown') => [false, $release, $other, false, 'changed', 'If both do the same to a database, type accept --all in development, and deploy the file that it writes. If not, make the file of the migration give what ran, such as with a RawSql.'];
        }

        yield 'with the same release' => [false, 'installed', $other, true, 'changed', 'Undo what changed it. Or, if both do the same to a database, type accept blog/20260101000000 in development, and deploy the file that it writes.'];
    }

    /** Whatever changed it, such as a comment that was edited after a new release. */
    public function testOneWithOtherSqlThatTheProjectAcceptsIsApplied(): void
    {
        $file = $this->file(0, 'a', null, "yield new RawSql('SELECT 1');");
        $ran = self::ran($file);
        $file = $this->file(0, 'a', null, "yield new RawSql('SELECT 1 NULL');");
        $accepted = $this->accepted($ran, $file);

        $status = new Status(self::target(), [$file], [$ran], accepted: $accepted);

        $this->assertSame([['applied 20260101000000_a'], [], [], true], [self::standings($status), $status->errors, $status->warnings, $status->isDone()]);
        $this->assertSame([null, true], [$status->migrations[0]->error, $status->migrations[0]->difference?->edited]);

        $file = $this->file(0, 'a', null, "yield new RawSql('SELECT 2');");

        $this->assertSame(['edited 20260101000000_a'], self::standings(new Status(self::target(), [$file], [$ran], accepted: $accepted)));
    }

    public function testOneRenamedWithSqlThatTheProjectAcceptsIsNoticed(): void
    {
        $old = self::ran($this->file(0, 'old', null, "yield new RawSql('SELECT 1');"));
        $file = $this->file(1, 'new', null, "yield new RawSql('SELECT 1 NULL');");
        $accepted = $this->accepted($old, $file);

        $this->assertSame(['missing 20260101000000_old', 'renamed 20260101000001_new'], self::standings(new Status(self::target(), [$file], [$old], accepted: $accepted)));
        $this->assertSame(['missing 20260101000000_old', 'pending 20260101000001_new'], self::standings(new Status(self::target(), [$file], [$old])));
    }

    public function testOnesWithNoFileAreAWarning(): void
    {
        $gone = [self::ran($this->file(1, 'b', 'blog')), self::ran($this->file(0, 'a'), name: "a\x1B[2K\n")];

        $status = new Status(self::target(), [], $gone);

        $this->assertSame(['missing 20260101000000_a\u{1B}[2K\u{A}', 'missing blog/20260101000001_b'], self::standings($status));
        $this->assertSame([null, $gone[1]], [$status->migrations[0]->file, $status->migrations[0]->attempt]);
        $this->assertSame([], $status->errors);
        $this->assertSame([self::missing('20260101000000_a\u{1B}[2K\u{A}', 'blog/20260101000001_b')], $status->warnings);
    }

    public function testOneThatWasNotUndoneIsStillThere(): void
    {
        $file = $this->file(0, 'a');

        $status = new Status(self::target(), [$file], [self::ran($file, State::Failed, Direction::Down)]);

        $this->assertSame(['applied 20260101000000_a'], self::standings($status));
    }

    public function testItsVersionAndItsModuleSayWhichOneItIsAndItsFileSaysItsName(): void
    {
        $file = $this->file(0, 'b', 'blog');

        $ran = new Status(self::target(), [$file], [self::ran($file, name: 'a')]);
        $stopped = new Status(self::target(), [$file], [self::ran($file, State::Stopped, name: 'a')]);

        $this->assertSame([['applied blog/20260101000000_b'], []], [self::standings($ran), $ran->errors]);
        $this->assertSame(['stopped blog/20260101000000_b'], self::standings($stopped));
        $this->assertStringStartsWith('blog/20260101000000_b stopped halfway: ', $stopped->errors[0]);
    }

    #[DataProvider('undone')]
    public function testOneThatLeftNothingIsPending(State $state, Direction $direction): void
    {
        $file = $this->file(0, 'a');
        $ran = self::ran($file, $state, $direction);

        $status = new Status(self::target(), [$file], [$ran]);

        $this->assertSame(['pending 20260101000000_a'], self::standings($status));
        $this->assertSame([$ran, []], [$status->migrations[0]->attempt, $status->errors]);
    }

    /** @return iterable<string, array{State, Direction}> */
    public static function undone(): iterable
    {
        yield 'it failed' => [State::Failed, Direction::Up];

        yield 'it was undone' => [State::Done, Direction::Down];
    }

    /**
     * @param list<Rule>   $off
     * @param string       $error what comes after its name, or nothing when there is no error
     * @param list<string> $flags
     */
    #[DataProvider('begun')]
    public function testOneThatBegan(State $state, int $done, ?string $code, bool $isBusy, array $off, string $standing, string $error, array $flags = [], Direction $direction = Direction::Up): void
    {
        $file = $this->file(0, 'a', 'blog');

        foreach ([[$file], []] as $files) {
            $status = new Status(self::target(), $files, [self::ran($file, $state, $direction, done: $done, total: 3, code: $code, flags: $flags)], $off, $isBusy);

            $this->assertSame(["{$standing} blog/20260101000000_a"], self::standings($status));
            $this->assertSame($error === '' ? [] : ["blog/20260101000000_a stopped halfway{$error} Until someone settles it with resolve, no migration runs."], $status->errors);
            $this->assertSame([$files[0] ?? null, [], $isBusy], [$status->migrations[0]->file, $status->warnings, $status->isBusy]);
        }
    }

    /** @return iterable<string, array{0: State, 1: int, 2: ?string, 3: bool, 4: list<Rule>, 5: string, 6: string, 7?: list<string>, 8?: Direction}> */
    public static function begun(): iterable
    {
        yield 'a run is at it' => [State::Running, 1, null, true, [], 'running', ''];

        yield 'no run is' => [State::Running, 1, null, false, [Rule::NoDrop], 'stopped', ': it began at 2026-12-26 14:18 UTC, and nothing says that it ended. It ran 1 of 3 statements, and the next one can have run too.'];

        yield 'nobody can tell' => [State::Running, 0, null, false, [Rule::OneRun], 'stopped', ', or a run is at it still, which nothing tells with Rule::OneRun off: it began at 2026-12-26 14:18 UTC, and nothing says that it ended. It ran 0 of 3 statements, and the next one can have run too.'];

        yield 'cut short after its last statement' => [State::Running, 3, null, false, [], 'stopped', ': it began at 2026-12-26 14:18 UTC, and nothing says that it ended. It ran 3 of 3 statements.'];

        yield 'it failed' => [State::Stopped, 2, "12\x1B05", false, [Rule::OneRun], 'stopped', ': it failed with the error 12\u{1B}05. It ran 2 of 3 statements, and the next one can have left something.'];

        yield 'it failed, while a run is going on' => [State::Stopped, 2, null, true, [], 'stopped', ': it failed. It ran 2 of 3 statements, and the next one can have left something.'];

        yield 'it failed in a transaction' => [State::Stopped, 2, '1062', false, [], 'stopped', ': it failed with the error 1062. It ran 2 of 3 statements, and all was rolled back but for rows in a table with no transactions.', ['in a transaction']];

        yield 'its transaction failed at the end' => [State::Stopped, 3, null, false, [], 'stopped', ': it failed. It ran 3 of 3 statements, and all was rolled back but for rows in a table with no transactions.', ['NoDrop off', 'in a transaction']];

        yield 'a run undoes it' => [State::Running, 1, null, true, [], 'running', '', [], Direction::Down];

        yield 'no run is undoing it' => [State::Running, 1, null, false, [Rule::OneRun], 'stopped', ', while it was undone, or a run is at it still, which nothing tells with Rule::OneRun off: it began at 2026-12-26 14:18 UTC, and nothing says that it ended. It ran 1 of 3 statements, and the next one can have run too.', [], Direction::Down];

        yield 'undoing it failed' => [State::Stopped, 1, '1451', false, [], 'stopped', ', while it was undone: it failed with the error 1451. It ran 1 of 3 statements, and the next one can have left something.', [], Direction::Down];

        yield 'it failed between two steps' => [State::Stopped, 1, '1072', false, [], 'stopped', ': it failed with the error 1072. It ran 1 of 3 statements, and the next one left nothing.', ['between steps']];

        yield 'undoing the steps that ran undid none' => [State::Failed, 0, '1051', false, [], 'stopped', ', while it was undone: it failed with the error 1051. It ran 0 of 3 statements, and the next one left nothing.', ['between steps'], Direction::Down];

        yield 'undoing them stopped' => [State::Stopped, 1, '1051', false, [], 'stopped', ', while it was undone: it failed with the error 1051. It ran 1 of 3 statements, and the next one can have left something.', ['between steps'], Direction::Down];
    }

    /** @param list<string> $flags */
    #[TestWith([State::Stopped, Direction::Up, ['between steps'], true])]
    #[TestWith([State::Failed, Direction::Down, ['between steps'], true])]
    #[TestWith([State::Stopped, Direction::Down, ['between steps'], false])]
    #[TestWith([State::Stopped, Direction::Up, [], false])]
    public function testInDevelopmentDownUndoesWhatStoppedBetweenTwoSteps(State $state, Direction $direction, array $flags, bool $isUndone): void
    {
        $file = $this->file(0, 'a');
        $attempt = self::ran($file, $state, $direction, done: 1, total: 3, flags: $flags);

        $error = new Status(self::target(), [$file], [$attempt], isProduction: false)->errors[0] ?? '';

        $this->assertStringEndsWith($isUndone ? 'Until down undoes what is there of it, or someone settles it with resolve, no migration runs.' : '. Until someone settles it with resolve, no migration runs.', $error);
        $this->assertSame($error, Status::halfway($attempt, $file, false, false));
        $this->assertStringEndsWith('. Until someone settles it with resolve, no migration runs.', Status::halfway($attempt, $file, false), 'Without that said, it is production.');
    }

    public function testThePolicySaysWhetherItIsProduction(): void
    {
        $answers = ['SELECT table_comment' => 'rak200/migrations, format 1', 'SELECT l.' => [], 'SELECT h.*' => [self::row(['state' => 'stopped', 'flags' => '["between steps"]'])]];

        foreach (['other' => false, 'test' => true] as $environment => $isUndone) {
            [$database, $policy] = $this->database($answers, static fn (Policy $policy): Policy => $policy->development($environment));

            $this->assertSame($isUndone, str_contains(Status::of($database, $policy)->errors[0] ?? '', 'Until down undoes what is there of it, or '));
        }
    }

    /** For the other commands that do not go on with it, and may not have read its file. */
    public function testWhatIsLeftOfOneIsSaidInTheSameWords(): void
    {
        $file = $this->file(0, 'a', 'blog');
        $attempt = self::ran($file, State::Stopped, Direction::Down, done: 1, total: 3, code: '1146');

        $this->assertSame('blog/20260101000000_a stopped halfway, while it was undone: it failed with the error 1146. It ran 1 of 3 statements, and the next one can have left something. Until someone settles it with resolve, no migration runs.', Status::halfway($attempt, null, false));
        $this->assertSame(new Status(self::target(), [$file], [$attempt])->errors, [Status::halfway($attempt, $file, false)]);
    }

    public function testAPendingOneHasToBeOneThatThePlanTakes(): void
    {
        $files = [$this->file(0, 'a', null, "yield new RawSql('DROP TABLE a');"), $this->file(1, 'b', null, 'yield 1;')];
        $ran = [self::ran($this->file(2, 'gone'), State::Done, Direction::Down)];

        $strict = new Status(self::target(), $files, $ran);
        $loose = new Status(self::target(), $files, $ran, [Rule::NoDrop]);

        $this->assertSame(['pending 20260101000000_a', 'pending 20260101000001_b'], self::standings($strict));
        $this->assertCount(2, $strict->errors);
        $this->assertStringStartsWith("{$files[0]->path}, step 1: ", $strict->errors[0]);
        $this->assertSame(["{$files[1]->path}, step 1: A step is a builder of a statement, or a RawSql, and this is int."], $loose->errors);
    }

    public function testAFileThatCannotBeRenderedIsNotTakenForAMissingOne(): void
    {
        $file = $this->file(1, 'b', null, 'yield 1;');

        $status = new Status(self::target(), [$file], [self::ran($this->file(0, 'a'))]);

        $this->assertSame(['missing 20260101000000_a', 'pending 20260101000001_b'], self::standings($status));
        $this->assertSame(["{$file->path}, step 1: A step is a builder of a statement, or a RawSql, and this is int."], $status->errors);
    }

    public function testTablesThatNoHistoryTellsOfAreTheFirstError(): void
    {
        $file = $this->file(0, 'a', null, 'yield 1;');

        $status = new Status(self::target(), [$file], [], doubt: self::OLDER_TABLES);

        $this->assertSame(['pending 20260101000000_a'], self::standings($status));
        $this->assertSame([self::OLDER_TABLES, "{$file->path}, step 1: A step is a builder of a statement, or a RawSql, and this is int."], $status->errors);
    }

    /**
     * @param non-empty-list<list<array<string, null|int|string>>> $rows      what the history has, each time it is read
     * @param Closure(): list<array<string, null|int|string>>      $locks     who has the lock, each time it is asked
     * @param list<string>                                         $standings
     * @param int                                                  $reads     how many times the history is read
     */
    #[DataProvider('races')]
    public function testARunThatEndsMeanwhileIsNotTakenForOneThatWasCutShort(array $rows, Closure $locks, array $standings, bool $isBusy, int $reads): void
    {
        [$database, $policy, $pdo] = $this->database([
            'SELECT table_comment' => 'rak200/migrations, format 1',
            'SELECT h.*' => FakePdo::series(...$rows),
            'SELECT EXISTS' => 1,
            'SELECT l.' => $locks,
        ]);

        $status = Status::of($database, $policy);

        $this->assertSame([$standings, $isBusy], [self::standings($status), $status->isBusy]);
        $this->assertSame($reads, self::times($pdo, 'SELECT h.*'));
    }

    /** @return iterable<string, array{list<list<array<string, null|int|string>>>, Closure, list<string>, bool, int}> */
    public static function races(): iterable
    {
        $lock = [['session' => 61, 'user' => null, 'host' => null, 'shown' => 1, 'sql' => null, 'statement' => null, 'seconds' => '0', 'waits' => 0]];
        $running = self::row(['state' => 'running', 'finished_at' => null]);
        $next = self::row(['id' => 2, 'version' => '20261226120001', 'state' => 'running', 'finished_at' => null]);

        yield 'none is running' => [[[self::row([])]], FakePdo::series([]), ['missing 20261226120000_add_plans'], false, 1];

        yield 'a run is at it' => [[[$running]], FakePdo::series($lock), ['running 20261226120000_add_plans'], true, 1];

        yield 'it was cut short' => [[[$running]], FakePdo::series([]), ['stopped 20261226120000_add_plans'], false, 2];

        yield 'it ended after it was read' => [[[$running], [self::row([])]], FakePdo::series([]), ['missing 20261226120000_add_plans'], false, 3];

        yield 'and a new run began' => [[[$running], [self::row([]), $next]], FakePdo::series([], $lock), ['missing 20261226120000_add_plans', 'running 20261226120001_add_plans'], true, 2];

        yield 'and that one ended too' => [[[$running], [self::row([]), $next], [self::row([]), ['state' => 'done', 'finished_at' => '2026-12-26 14:18:42.000000'] + $next]], FakePdo::series([]), ['missing 20261226120000_add_plans', 'missing 20261226120001_add_plans'], false, 4];
    }

    public function testItReadsTheFilesAndTheRulesOfTheEnvironment(): void
    {
        $file = $this->folder->migration("yield new RawSql('DROP TABLE a');", 'migrations/20260101000000_a.php');

        [$database, $policy] = $this->database(['SELECT EXISTS' => 0, 'SELECT l.' => []]);
        $this->assertStringStartsWith("{$file->path}, step 1: ", Status::of($database, $policy)->errors[0]);

        [$database, $policy] = $this->database(['SELECT EXISTS' => 0, 'SELECT l.' => []], static fn (Policy $policy): Policy => $policy->turnOffIn('test', Rule::NoDrop));
        $this->assertSame([], Status::of($database, $policy)->errors);

        [$database, $policy] = $this->database(['SELECT EXISTS' => 0, 'SELECT l.' => []], static fn (Policy $policy): Policy => $policy->turnOffIn('production', Rule::NoDrop));
        $this->assertCount(1, Status::of($database, $policy)->errors);
    }

    public function testItReadsWhatTheProjectAccepts(): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1 NULL');", 'migrations/20260101000000_a.php');
        $calls = "->targets('12.3')->folders('migrations')->turnOff(Rak200\\Migrations\\Rule::RightDatabase)";
        $answers = [
            'SELECT table_comment' => 'rak200/migrations, format 1',
            'SELECT h.*' => [self::row(['version' => '20260101000000', 'name' => 'a', 'checksum' => 'what ran'])],
            'SELECT EXISTS' => 1,
            'SELECT l.' => [],
        ];

        foreach (['what it gives' => 'edited', self::recorded($file)->checksum => 'applied'] as $checksum => $standing) {
            [$database, $policy] = $this->database($answers, fn (): Policy => $this->folder->accepting('what ran', $checksum, $calls));

            $this->assertSame(["{$standing} 20260101000000_a"], self::standings(Status::of($database, $policy)));
        }
    }

    public function testItAsksForOlderTablesOnlyWhenNothingRan(): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');

        [$database, $policy] = $this->database(['SELECT EXISTS' => 1, 'SELECT l.' => []]);
        $this->assertSame([self::OLDER_TABLES], Status::of($database, $policy)->errors);

        [$database, $policy, $pdo] = $this->database([
            'SELECT table_comment' => 'rak200/migrations, format 1',
            'SELECT h.*' => [self::row(['version' => '20250101000000'])],
            'SELECT EXISTS' => 1,
            'SELECT l.' => [],
        ]);
        $this->assertSame([], Status::of($database, $policy)->errors);
        $this->assertSame(1, self::times($pdo, 'SELECT EXISTS'), 'The history asks whether it is alone.');
    }

    public function testItComparesTheFilesWithAnotherHistoryOfTheDatabase(): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $recorded = self::recorded($file);
        [$database, $policy] = $this->database([
            'SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_type IN (\'BASE TABLE\', \'SYSTEM VERSIONED\') AND table_schema = ? AND NOT (' => 0,
            'SELECT EXISTS' => 1,
            'SELECT table_schema AS place' => [['place' => 'app', 'name' => 'old_history']],
            'SELECT h.*' => [self::row(['version' => '20260101000000', 'name' => 'a', 'checksum' => $recorded->checksum, 'file_checksum' => $recorded->fileChecksum, 'sql' => $recorded->sql])],
            'SELECT l.' => [],
        ]);

        $errors = Status::of($database, $policy)->errors;

        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('The history `app`.`migrations_history` has nothing, and `app`.`old_history`, in the same database, says that 20260101000000_a ran', $errors[0]);
    }

    public function testItTakesTheLateOnesThatMayRun(): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $answers = ['SELECT table_comment' => 'rak200/migrations, format 1', 'SELECT h.*' => [self::row([])], 'SELECT EXISTS' => 1, 'SELECT l.' => []];

        [$database, $policy] = $this->database($answers);

        $this->assertCount(1, Status::of($database, $policy)->errors);
        $this->assertSame([], Status::of($database, $policy, [new Version('20260101000000')])->errors);
    }

    public function testTheRunItselfHasTheLockAndLooksForNoOther(): void
    {
        [$database, $policy, $pdo] = $this->database([
            'SELECT table_comment' => 'rak200/migrations, format 1',
            'SELECT h.*' => [self::row(['state' => 'running', 'finished_at' => null])],
            'SELECT EXISTS' => 1,
        ]);

        $status = Status::of($database, $policy, hasLock: true);

        $this->assertSame([['stopped 20261226120000_add_plans'], false, 0], [self::standings($status), $status->isBusy, self::times($pdo, 'SELECT l.')]);
    }

    /** Writes a migration, with SQL of its own when none is given, and gives its file as the project has it. */
    private function file(int $number, string $name, ?string $module = null, ?string $body = null): MigrationFile
    {
        $body ??= "yield new RawSql('SELECT {$number}, \"{$name}\"');";
        $path = $this->folder->migration($body, ($module === null ? '' : "{$module}/") . "2026010100000{$number}_{$name}.php")->path;

        return new MigrationFile($path, $module);
    }

    /** The SQL that a file gives, accepted in the place of what ran. */
    private function accepted(Attempt $ran, MigrationFile $file): Acceptances
    {
        return $this->folder->accepting($ran->recorded->checksum, self::recorded($file)->checksum, "->targets('12.3')->folders('.')")->accepted;
    }

    private static function target(): Target
    {
        return new Target(new MariaDbDialect('12.3.4'));
    }

    private static function recorded(MigrationFile $file, ?Target $target = null): RecordedMigration
    {
        return RecordedMigration::fromPlan(new PlannedMigration($file, $target ?? self::target()));
    }

    /**
     * What the history has of a file that ran, or began to.
     *
     * @param list<string> $flags
     */
    private static function ran(
        MigrationFile $file,
        State $state = State::Done,
        Direction $direction = Direction::Up,
        int $total = 1,
        int $done = 1,
        ?string $code = null,
        ?Target $target = null,
        ?RecordedMigration $recorded = null,
        ?string $name = null,
        array $flags = []
    ): Attempt {
        return new Attempt(1, $file->module, $file->version, $name ?? $file->name, $direction, $state, 1, $recorded ?? self::recorded($file, $target), $total, $done, $code, new DateTimeImmutable('2026-12-26 14:18:40', new DateTimeZone('UTC')), null, $flags);
    }

    /** @return list<string> where each one stands, and its name */
    private static function standings(Status $status): array
    {
        return array_map(static fn (MigrationStatus $migration): string => "{$migration->standing->value} {$migration->name}", $status->migrations);
    }

    private static function missing(string ...$names): string
    {
        $lines = '';

        foreach ($names as $name) {
            $lines .= "  {$name}\n";
        }

        return "These ran, and have no file here:\n\n{$lines}\nEither this code is older than the database, or the files are gone, and a new database would not have what they did.";
    }

    /**
     * @param array<string, Answer|Closure(): Answer> $answers
     * @param null|Closure(Policy): Policy            $change
     *
     * @return array{Database, Policy, FakePdo}
     */
    private function database(array $answers, ?Closure $change = null): array
    {
        $this->folder->mkdir('migrations');
        $policy = Policy::create()->targets('12.3')->folders("{$this->folder->path}/migrations")->turnOff(Rule::RightDatabase);
        $policy = $change === null ? $policy : $change($policy);
        $pdo = new FakePdo('mysql', '12.3.4-MariaDB', ['SELECT CONCAT(' => 'db-1/app'] + $answers);

        return [new Database(new Connection($pdo, 'test'), $policy), $policy, $pdo];
    }

    /** How many of the statements that ran start so. */
    private static function times(FakePdo $pdo, string $start): int
    {
        return count(array_filter($pdo->ran, static fn (array $ran): bool => str_starts_with($ran[0], $start)));
    }

    /**
     * @param array<string, null|int|string> $changes
     *
     * @return array<string, null|int|string>
     */
    private static function row(array $changes): array
    {
        $recorded = new RecordedMigration(self::target(), 'a', 'b', '{"format":1,"steps":[]}');

        return $changes + [
            'id' => 1,
            'module' => null,
            'version' => '20261226120000',
            'name' => 'add_plans',
            'direction' => 'up',
            'state' => 'done',
            'batch' => 1,
            'checksum' => $recorded->checksum,
            'file_checksum' => $recorded->fileChecksum,
            'dialect' => 'mariadb',
            'dialect_version' => '12.3.4',
            'sql' => $recorded->sql,
            'down_sql' => null,
            'sql_builder_version' => null,
            'statements_total' => 1,
            'statements_done' => 1,
            'error_code' => null,
            'started_at' => '2026-12-26 14:18:40.878583',
            'finished_at' => '2026-12-26 14:18:41.000000',
            'flags' => '[]',
        ];
    }
}
