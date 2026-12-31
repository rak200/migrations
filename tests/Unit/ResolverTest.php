<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Baseline;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Exception\ChangedPlanException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Resolution;
use Rak200\Migrations\Resolver;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;

use function array_map;
use function preg_match;
use function rename;
use function str_replace;
use function str_starts_with;
use function unlink;

/**
 * What it finds of a migration, and what it writes of what a person says of it. That the next run then
 * does the right thing is for the database group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(Baseline::class)]
#[CoversClass(Resolution::class)]
#[CoversClass(Resolver::class)]
final class ResolverTest extends TestCase
{
    private const string VERSION = '20260101000000';

    /** A run of another session, as MariaDB shows it. */
    private const array HOLDER = [['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => null, 'statement' => null, 'seconds' => '0', 'waits' => 0]];

    /** What it writes of a migration. */
    private const array ADDED = ['start', 'finish done 0 0'];

    /** The same for one alone, with the lock. */
    private const array RECORDED = ['lock', 'BEGIN', ...self::ADDED, 'COMMIT', 'release'];

    /** What undid a migration when it was applied. */
    private const string THEN = '{"format":1,"transaction":true,"erases":false,"steps":[[{"sql":"SELECT 3","parameters":[]}]]}';

    /** What is recorded of a `down()` that selects 0. */
    private const string DOWN = '{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"SELECT 0","parameters":[]}]]}';

    private TemporaryFolder $folder;

    /** The server of the last resolver. */
    private FakePdo $pdo;

    private string $said = '';

    /** @var list<int> */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        $this->folder->mkdir('migrations');
        $this->folder->mkdir('modules');
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    /**
     * @param null|array<string, string>          $last what the last attempt was, or null when there was none
     * @param array{string, int, string, ?string} $row  what it adds: the direction, the run, the SQL of which time and what undoes it
     */
    #[DataProvider('sayings')]
    public function testWhatAPersonSaysIsOneAttemptMore(?array $last, bool $hasFile, bool $isApplied, array $row): void
    {
        $recorded = ['then' => self::recorded($this->file('then'), self::THEN, '0.20.0')];
        $file = $this->add(self::VERSION, body: "yield new RawSql('SELECT 1');", down: "yield new RawSql('SELECT 0');");
        $recorded['now'] = self::recorded($file, self::DOWN);
        $hasFile || unlink($file->path);
        $resolver = $this->resolver($last === null ? [] : [self::row($recorded['then'], $last)]);

        $resolution = $resolver->plan(new Version(self::VERSION), $isApplied);

        $this->assertInstanceOf(Resolution::class, $resolution);
        $this->assertInstanceOf($hasFile ? MigrationFile::class : Attempt::class, $resolution->migration);
        $this->assertSame([$last === null ? null : 5, $isApplied], [$resolution->attempt?->id, $resolution->isApplied]);
        $of = $recorded[$row[2]];
        $this->assertEquals(new RecordedMigration($of->target, $of->checksum, $of->fileChecksum, $of->sql, $row[3], $of->release), $resolution->recorded);
        $this->assertSame([], $this->ran(), 'It writes nothing before a person says yes.');

        $resolver->record($resolution);

        $this->assertSame([self::RECORDED, ''], [$this->ran(), $this->said]);
        $this->assertSame(
            [[null, self::VERSION, 'a', $row[0], $row[1], $of->checksum, $of->sql, $row[3], '["RightDatabase off","resolve"]', $of->release]],
            $this->written()
        );
    }

    /** @return iterable<string, array{null|array<string, string>, bool, bool, array{string, int, string, ?string}}> */
    public static function sayings(): iterable
    {
        yield 'cut short, and finished by hand' => [['state' => 'running'], true, true, ['up', 3, 'now', self::DOWN]];

        yield 'cut short, and undone by hand' => [['state' => 'running'], true, false, ['down', 3, 'then', self::THEN]];

        yield 'stopped, and finished by hand' => [['state' => 'stopped'], true, true, ['up', 3, 'now', self::DOWN]];

        yield 'stopped, and undone by hand' => [['state' => 'stopped'], true, false, ['down', 3, 'then', self::THEN]];

        yield 'finished by hand, with its file gone' => [['state' => 'stopped'], false, true, ['up', 3, 'then', self::THEN]];

        yield 'undone by hand, with its file gone' => [['state' => 'stopped'], false, false, ['down', 3, 'then', self::THEN]];

        yield 'to be undone, and still there' => [['direction' => 'down', 'state' => 'stopped'], true, true, ['up', 3, 'now', self::DOWN]];

        yield 'to be undone, and not there any more' => [['direction' => 'down', 'state' => 'running'], true, false, ['down', 3, 'then', self::THEN]];

        yield 'made by hand, and never run' => [null, true, true, ['up', 9, 'now', self::DOWN]];

        yield 'made by hand after it failed' => [['state' => 'failed'], true, true, ['up', 9, 'now', self::DOWN]];

        yield 'made by hand after it was undone, with its file gone' => [['direction' => 'down'], false, true, ['up', 9, 'then', self::THEN]];

        yield 'applied, and not there any more' => [[], true, false, ['down', 3, 'then', self::THEN]];

        yield 'not undone, and not there any more' => [['direction' => 'down', 'state' => 'failed'], false, false, ['down', 3, 'then', self::THEN]];

        // What was recorded undoes only the steps that ran, so it goes with none of these.
        $between = ['flags' => '["NoDrop off","between steps"]'];

        yield 'stopped between two steps, and finished by hand' => [$between + ['state' => 'stopped'], true, true, ['up', 3, 'now', self::DOWN]];

        yield 'stopped between two steps, and undone by hand' => [$between + ['state' => 'stopped'], true, false, ['down', 3, 'then', null]];

        yield 'stopped between two steps, and finished by hand, with its file gone' => [$between + ['state' => 'stopped'], false, true, ['up', 3, 'then', null]];

        yield 'stopped between two steps, not undone, and finished by hand' => [$between + ['direction' => 'down', 'state' => 'failed'], true, true, ['up', 3, 'now', self::DOWN]];

        yield 'stopped between two steps, not undone, and not there any more' => [$between + ['direction' => 'down', 'state' => 'failed'], false, false, ['down', 3, 'then', null]];

        yield 'made by hand after what ran was undone, with its file gone' => [$between + ['direction' => 'down'], false, true, ['up', 9, 'then', null]];
    }

    /** @param null|array<string, string> $last */
    #[DataProvider('known')]
    public function testWhatTheHistorySaysAlreadyIsNotRecordedAgain(?array $last, bool $isApplied): void
    {
        $recorded = self::recorded($this->file('then'));
        $this->file('now');

        $this->assertNull($this->resolver($last === null ? [] : [self::row($recorded, $last)])->plan(new Version(self::VERSION), $isApplied));
        $this->assertSame([], $this->ran());
    }

    /** @return iterable<string, array{null|array<string, string>, bool}> */
    public static function known(): iterable
    {
        yield 'it was applied' => [[], true];

        yield 'it was not undone' => [['direction' => 'down', 'state' => 'failed'], true];

        yield 'it never ran' => [null, false];

        yield 'it failed, and left nothing' => [['state' => 'failed'], false];

        yield 'it was undone' => [['direction' => 'down'], false];
    }

    /**
     * @param array<string, string> $last what the last attempt was, as in {@see self::row()}
     * @param null|string           $then the body of the `down()` that it had, or null for none
     * @param null|string           $now  the same, for its file now
     * @param null|string           $new  what is recorded then
     */
    #[DataProvider('reversals')]
    public function testWhatUndoesOneThatIsAppliedCanBeRecordedAgain(array $last, ?string $then, ?string $now, ?string $new): void
    {
        $before = self::recorded($this->add(self::VERSION, body: "yield new RawSql('SELECT 1');", down: $then));
        // Another file, with the same SQL.
        $after = $this->add(self::VERSION, body: "yield new RawSql('SELECT 1'); // Again.", down: $now);
        $resolver = $this->resolver([self::row($before, $last)]);

        $resolution = self::found($resolver->plan(new Version(self::VERSION), true));

        $this->assertTrue($resolution->isOnlyReversal());
        $this->assertEquals([$after, 5, self::recorded($after)], [$resolution->migration, $resolution->attempt->id, $resolution->recorded]);

        $resolver->record($resolution);

        $this->assertSame(self::RECORDED, $this->ran());
        $this->assertSame([[null, self::VERSION, 'a', 'up', 3, $before->checksum, $before->sql, $new, '["RightDatabase off","resolve"]', $before->release]], $this->written());
    }

    /** @return iterable<string, array{array<string, string>, null|string, null|string, null|string}> */
    public static function reversals(): iterable
    {
        $down = "yield new RawSql('SELECT 0');";

        yield 'a down() written since' => [[], null, $down, self::DOWN];

        yield 'one that is not there any more' => [[], $down, null, null];

        yield 'another one' => [['flags' => '["resolve"]'], "yield new RawSql('SELECT 2');", $down, self::DOWN];

        yield 'one that has nothing to do now' => [[], $down, 'return [];', '{"format":1,"transaction":true,"erases":false,"steps":[]}'];

        yield 'of one that was not undone' => [['direction' => 'down', 'state' => 'failed'], null, $down, self::DOWN];
    }

    /** What ran is there still, and its `down()` can be written after the project accepted the other. */
    public function testWhatUndoesOneWithOtherSqlAcceptedIsRecordedWithWhatRan(): void
    {
        $before = self::recorded($this->build("yield new RawSql('SELECT 1 NULL');"), release: '0.20.0');
        $after = $this->add(self::VERSION, body: "yield new RawSql('SELECT 1');", down: "yield new RawSql('SELECT 0');");
        $rows = [self::row($before)];

        $this->assertNull($this->resolver($rows)->plan(new Version(self::VERSION), true));

        $resolver = $this->resolver($rows, policy: $this->folder->accepting($before->checksum, self::recorded($after)->checksum, "->targets('12.3')->folders('migrations')"));
        $resolver->record(self::found($resolver->plan(new Version(self::VERSION), true)));

        $this->assertSame([[null, self::VERSION, 'a', 'up', 3, $before->checksum, $before->sql, self::DOWN, '["RightDatabase off","resolve"]', '0.20.0']], $this->written());
    }

    /** @param Closure(self): list<array<string, null|int|string>> $rows writes the file, and gives what the history has of it */
    #[DataProvider('kept')]
    public function testWhatUndoesItIsKeptOtherwise(Closure $rows): void
    {
        $this->assertNull($this->resolver($rows($this))->plan(new Version(self::VERSION), true));
    }

    /** @return iterable<string, array{Closure(self): list<array<string, null|int|string>>}> */
    public static function kept(): iterable
    {
        $down = "yield new RawSql('SELECT 0');";

        yield 'the file gives the same' => [static function (self $test) use ($down): array {
            $test->add(self::VERSION, body: 'return [];', down: $down);

            return [self::row(self::recorded($test->add(self::VERSION, body: "yield new RawSql('SELECT 1');", down: $down)))];
        }];

        yield 'the file is gone' => [static function (self $test): array {
            $file = $test->file('then');
            $rows = [self::row(self::recorded($file))];
            unlink($file->path);

            return $rows;
        }];

        yield 'the file gives other SQL to apply it too' => [static function (self $test) use ($down): array {
            $rows = [self::row(self::recorded($test->file('then')))];
            $test->add(self::VERSION, body: "yield new RawSql('SELECT 2');", down: $down);

            return $rows;
        }];

        yield 'the file gives no SQL to apply it' => [static function (self $test) use ($down): array {
            $rows = [self::row(self::recorded($test->file('then')))];
            $test->add(self::VERSION, body: 'yield 1;', down: $down);

            return $rows;
        }];

        yield 'what it made is older than it' => [static function (self $test) use ($down): array {
            $rows = [self::row(self::recorded($test->add(self::VERSION, body: "yield new RawSql('SELECT 1');")), ['flags' => '["baseline"]'])];
            $test->add(self::VERSION, body: "yield new RawSql('SELECT 1');", down: $down);

            return $rows;
        }];
    }

    public function testADownThatCannotBeRenderedIsNotRecorded(): void
    {
        $file = $this->add(self::VERSION, down: 'yield 1;');

        $this->expectExceptionObject(new InvalidMigrationException("{$file->path}, step 1 of down(): A step is a builder of a statement, or a RawSql, and this is int."));

        $this->resolver([])->plan(new Version(self::VERSION), true);
    }

    /**
     * With the rule off, a server cuts a value that does not fit, and says nothing.
     *
     * @param list<Rule> $off
     */
    #[TestWith([[], 'false'])]
    #[TestWith([[Rule::StrictMode], 'true'])]
    public function testItKnowsWhetherTheServerIsStrict(array $off, string $erases): void
    {
        $column = "Column::create('note', DataType::Int)";
        $this->add(self::VERSION, body: "yield new RawSql('SELECT 1');", down: "yield Table::alter('users')->modifyColumn({$column}->nullable(false), {$column});");

        $resolution = self::found($this->resolver([], off: $off)->plan(new Version(self::VERSION), true));

        $this->assertStringStartsWith('{"format":1,"transaction":false,"erases":' . $erases . ',"steps":[[{"sql":"ALTER TABLE `users` MODIFY COLUMN `note` INT NOT NULL",', (string) $resolution->recorded->downSql);
    }

    public function testWhatSomeoneElseSaidMeanwhileIsNoReasonToFail(): void
    {
        $recorded = self::recorded($this->file('then'));
        $resolver = $this->resolver(FakePdo::series([self::row($recorded, ['state' => 'stopped'])], [self::row($recorded, ['id' => 6])]));

        $resolver->record(self::found($resolver->plan(new Version(self::VERSION), true)));

        $this->assertSame(['lock', 'release'], $this->ran());
    }

    /**
     * @param array<string, int|string> $then what the last attempt is once a person said yes
     */
    #[TestWith([['id' => 6]])]
    #[TestWith([['state' => 'running']])]
    #[TestWith([['statements_done' => 0]])]
    public function testNothingIsRecordedWhenItIsNotAsItWasShown(array $then): void
    {
        $recorded = self::recorded($this->file('then'));
        $resolver = $this->resolver(FakePdo::series([self::row($recorded, ['state' => 'stopped'])], [self::row($recorded, $then + ['state' => 'stopped'])]));
        $shown = self::found($resolver->plan(new Version(self::VERSION), false));

        try {
            $resolver->record($shown);
            $this->fail('It was recorded.');
        } catch (ChangedPlanException $error) {
            $this->assertSame('What was shown is not so any more, so nothing was recorded. Someone else settled it, a run was at it, or a file changed.', $error->getMessage());
            $this->assertSame(['lock', 'release'], $this->ran());
        }
    }

    public function testAFileThatChangesMeanwhileCountsWhereItsSqlIsRecorded(): void
    {
        $file = $this->file('then');
        $resolver = $this->resolver([self::row(self::recorded($file), ['state' => 'stopped'])]);
        $applied = self::found($resolver->plan(new Version(self::VERSION), true));
        $undone = self::found($resolver->plan(new Version(self::VERSION), false));
        $this->file('now');

        $resolver->record($undone);
        $this->assertSame(self::RECORDED, $this->ran());

        $this->expectException(ChangedPlanException::class);
        $resolver->record($applied);
    }

    public function testADownThatChangesMeanwhileCountsToo(): void
    {
        $this->add(self::VERSION, down: "yield new RawSql('SELECT 0');");
        $resolver = $this->resolver([]);
        $shown = self::found($resolver->plan(new Version(self::VERSION), true));
        $this->add(self::VERSION, down: "yield new RawSql('SELECT -1');");

        $this->expectException(ChangedPlanException::class);

        $resolver->record($shown);
    }

    public function testAFileWithAnotherNameIsNotWhatWasShown(): void
    {
        $file = $this->file('then');
        $resolver = $this->resolver([]);
        $shown = self::found($resolver->plan(new Version(self::VERSION), true));
        rename($file->path, str_replace('_a.php', '_b.php', $file->path));

        $this->expectException(ChangedPlanException::class);

        $resolver->record($shown);
    }

    public function testAVersionOfMoreThanOneModuleNeedsItsModule(): void
    {
        $shop = self::row(self::recorded($this->file('shop', 'shop')), ['module' => 'shop', 'state' => 'stopped']);
        $this->file('blog', 'blog');
        unlink("{$this->folder->path}/modules/shop/" . self::VERSION . '_a.php');
        $resolver = $this->resolver([$shop]);

        foreach (['shop', 'blog'] as $module) {
            $this->assertSame($module, $resolver->plan(new Version(self::VERSION), true, $module)?->migration->module);
        }

        $this->expectExceptionObject(new InvalidArgumentException('More than one migration has the version 20260101000000. Say the module too: shop/20260101000000 or blog/20260101000000.'));

        $resolver->plan(new Version(self::VERSION), true);
    }

    public function testAVersionAloneIsTheOneOfNoModuleFirst(): void
    {
        $this->file('blog', 'blog');
        $this->assertSame('blog', $this->resolver([])->plan(new Version(self::VERSION), true)?->migration->module);

        $this->file('none');
        $resolver = $this->resolver([]);

        $this->assertNull(self::found($resolver->plan(new Version(self::VERSION), true))->migration->module);
        $this->assertSame('blog', $resolver->plan(new Version(self::VERSION), true, 'blog')?->migration->module);
    }

    #[TestWith(['20260101000001', null, '20260101000001'])]
    #[TestWith(['20260101000001', 'blog', 'blog/20260101000001'])]
    #[TestWith(['20260101000000', "wiki\x1B[2K", 'wiki\u{1B}[2K/20260101000000'])]
    #[TestWith(['20260101000000', '', '/20260101000000'])]
    public function testAMigrationThatIsNowhereIsAMistake(string $version, ?string $module, string $name): void
    {
        $this->file('blog', 'blog');

        $this->expectExceptionObject(new InvalidArgumentException("There is no migration {$name}, in the folders or in the history."));

        $this->resolver([self::row(self::recorded($this->file('none')))])->plan(new Version($version), true, $module);
    }

    /** The history would have that one alone, and the others would look as if they never ran. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTablesThatNoHistoryTellsOfStopIt(bool $isApplied): void
    {
        $this->file('now');

        $this->expectExceptionObject(new RefusedException('The database has tables, and no history of what made them, so nothing says which of these migrations it has already. baseline records that: --to= takes the version of the last one that it has, or none.'));

        $this->resolver([], ['SELECT table_comment' => false, 'SELECT EXISTS' => 1])->plan(new Version(self::VERSION), $isApplied);
    }

    public function testADatabaseWithNoTableDoesNotHaveOneThatMakesATable(): void
    {
        $recorded = self::recorded($this->build("yield new RawSql('CREATE TABLE plans (id INT)');"));
        $resolver = $this->resolver([self::row($recorded, ['state' => 'stopped'])], ['SELECT EXISTS' => 0]);

        $this->assertInstanceOf(Resolution::class, $resolver->plan(new Version(self::VERSION), false));

        $this->expectExceptionObject(new RefusedException('20260101000000_a makes a table, and the database db-1/app has none. So it does not have all of it.'));

        $resolver->plan(new Version(self::VERSION), true);
    }

    public function testAFileThatCannotBeRenderedCountsWhereItsSqlIsRecorded(): void
    {
        $recorded = self::recorded($this->file('then'));
        $file = $this->build('yield 1;');
        $resolver = $this->resolver([self::row($recorded, ['state' => 'stopped'])]);

        $this->assertInstanceOf(Resolution::class, $resolver->plan(new Version(self::VERSION), false));

        $this->expectExceptionObject(new InvalidMigrationException("{$file->path}, step 1: A step is a builder of a statement, or a RawSql, and this is int."));

        $resolver->plan(new Version(self::VERSION), true);
    }

    public function testNothingIsRecordedWhileARunIsGoingOn(): void
    {
        $recorded = self::recorded($this->file('then'));
        $busy = new BusyException('Another run is going on in db-1/app, so nothing was recorded. It is of deployer, in session 61.');

        try {
            $this->resolver([self::row($recorded, ['state' => 'running'])], ['SELECT l.' => self::HOLDER])->plan(new Version(self::VERSION), true);
            $this->fail('It was found.');
        } catch (BusyException $error) {
            $this->assertSame($busy->getMessage(), $error->getMessage());
        }

        $resolver = $this->resolver([self::row($recorded, ['state' => 'stopped'])], ['SELECT l.' => FakePdo::series([], self::HOLDER), 'SELECT GET_LOCK' => 0]);
        $shown = self::found($resolver->plan(new Version(self::VERSION), true));

        try {
            $resolver->record($shown);
            $this->fail('It was recorded.');
        } catch (BusyException $error) {
            $this->assertSame([$busy->getMessage(), ['lock']], [$error->getMessage(), $this->ran()]);
        }
    }

    public function testItMakesTheHistoryWhereThereIsNone(): void
    {
        $this->file('now');
        $resolver = $this->resolver([], ['SELECT table_comment' => false, 'SELECT EXISTS' => 0]);

        $resolver->record(self::found($resolver->plan(new Version(self::VERSION), true)));

        $this->assertSame(['lock', 'create', 'BEGIN', 'start', 'finish done 0 0', 'COMMIT', 'release'], $this->ran());
    }

    public function testItWaitsForAnotherSessionAndSaysSo(): void
    {
        $this->file('now');
        $resolver = $this->resolver([], ['INSERT INTO' => FakePdo::series(FakePdo::error('HY000', 1205), 7), 'SHOW WARNINGS' => []]);

        $resolver->record(self::found($resolver->plan(new Version(self::VERSION), true)));

        $this->assertSame(["Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n", [1]], [$this->said, $this->pauses]);
        $this->assertSame(['lock', 'BEGIN', 'start', 'ROLLBACK', 'BEGIN', 'start', 'finish done 0 0', 'COMMIT', 'release'], $this->ran());
    }

    public function testWhatCannotBeWrittenLeavesNothingAndFreesTheLock(): void
    {
        $this->file('now');
        $resolver = $this->resolver([], ['UPDATE' => $refused = FakePdo::error('42000', 1142)]);
        $shown = self::found($resolver->plan(new Version(self::VERSION), true));

        try {
            $resolver->record($shown);
            $this->fail('It was recorded.');
        } catch (PDOException $error) {
            $this->assertSame([$refused, ['lock', 'BEGIN', 'start', 'finish done 0 0', 'ROLLBACK', 'release']], [$error, $this->ran()]);
        }
    }

    public function testAnOlderDatabaseHasEachOneUpToAVersion(): void
    {
        // What undoes the first would drop what is older than it.
        $files = [$this->add('20260101000000', down: "yield new RawSql('SELECT 0');"), $this->add('20260102000000', 'blog'), $this->add('20260102000000', 'shop'), $this->add('20260103000000', 'blog')];
        // It was tried before a person knew that the database is older.
        $failed = self::row(self::recorded($this->file('then', 'wiki')), ['state' => 'failed']);
        unlink("{$this->folder->path}/modules/wiki/" . self::VERSION . '_a.php');
        $resolver = $this->resolver(static fn (): array => [$failed]);

        $baseline = $resolver->baseline($to = new Version('20260102000000'));

        $this->assertInstanceOf(Baseline::class, $baseline);
        $this->assertSame($to, $baseline->to);
        $this->assertEquals([$files[0], $files[1], $files[2]], array_map(static fn (Resolution $resolution): Attempt|MigrationFile => $resolution->migration, $baseline->resolutions));
        $this->assertSame([5, null, null], array_map(static fn (Resolution $resolution): ?int => $resolution->attempt?->id, $baseline->resolutions));
        $this->assertEquals([$files[3]], $baseline->pending);
        $this->assertSame([], $this->ran(), 'It writes nothing before a person says yes.');

        $resolver->record($baseline);

        $this->assertSame([['lock', 'BEGIN', ...self::ADDED, ...self::ADDED, ...self::ADDED, 'COMMIT', 'release'], ''], [$this->ran(), $this->said]);
        $this->assertSame(array_map(static fn (MigrationFile $file): array => [
            $file->module, $file->version->value, 'a', 'up', 9, self::recorded($file)->checksum, self::recorded($file)->sql, null, '["RightDatabase off","baseline"]', self::recorded($file)->release,
        ], [$files[0], $files[1], $files[2]]), $this->written());
    }

    /** With nothing in the history, `migrate` would have the same doubt again. */
    public function testThatAnOlderDatabaseHasNoneIsSaidOfEachOne(): void
    {
        $files = [$this->add('20260101000000'), $this->add('20260102000000', 'blog', "yield new RawSql('CREATE TABLE plans (id INT)');")];
        $resolver = $this->resolver(static fn (): array => [], ['SELECT table_comment' => false, 'SELECT EXISTS' => 0]);

        $baseline = self::found($resolver->baseline(null));

        $none = array_map(static fn (MigrationFile $file): Resolution => new Resolution($file, null, false, self::recorded($file)), $files);
        $this->assertEquals(new Baseline(null, $none, $files), $baseline);
        $this->assertSame([], $this->ran());

        $resolver->record($baseline);

        $this->assertSame(['lock', 'create', 'BEGIN', ...self::ADDED, ...self::ADDED, 'COMMIT', 'release'], $this->ran());
        $this->assertSame(array_map(static fn (MigrationFile $file): array => [
            $file->module, $file->version->value, 'a', 'down', 9, self::recorded($file)->checksum, self::recorded($file)->sql, null, '["RightDatabase off","baseline"]', self::recorded($file)->release,
        ], $files), $this->written());
    }

    /**
     * @param null|string                       $to   the last version of the two that it has, or null for none
     * @param array<int, array<string, string>> $last what the last attempt was of the first migration, of the second and so on
     */
    #[DataProvider('saidAlready')]
    public function testABaselineThatTheHistorySaysAlreadyIsNotRecordedAgain(?string $to, array $last): void
    {
        $this->add('20260101000000');
        $this->add('20260102000000');

        $this->assertNull($this->older($last)->baseline($to === null ? null : new Version($to)));
        $this->assertSame([], $this->ran());
    }

    /** @return iterable<string, array{null|string, array<int, array<string, string>>}> */
    public static function saidAlready(): iterable
    {
        yield 'it has the one' => ['20260101000000', [1 => []]];

        yield 'it has both' => ['20260102000000', [1 => [], 2 => []]];

        yield 'one was not undone' => ['20260102000000', [1 => ['direction' => 'down', 'state' => 'failed'], 2 => []]];

        yield 'a later one ran since' => ['20260101000000', [1 => [], 2 => []]];

        yield 'a later one stopped halfway since' => ['20260101000000', [1 => [], 2 => ['state' => 'stopped']]];

        yield 'one failed, and left nothing' => [null, [1 => ['state' => 'failed']]];

        yield 'one was undone' => [null, [1 => ['direction' => 'down']]];
    }

    /** @param array<int, array<string, string>> $last as above */
    #[DataProvider('tooLate')]
    public function testABaselineIsOnlyForAHistoryThatSaysNothing(?string $to, array $last, string $message): void
    {
        $this->add('20260101000000');
        $this->add('20260102000000');

        $this->expectExceptionObject(new RefusedException($message));

        $this->older($last)->baseline($to === null ? null : new Version($to));
    }

    /** @return iterable<string, array{null|string, array<int, array<string, string>>, string}> */
    public static function tooLate(): iterable
    {
        $has = static fn (string $name): string => "The history says already that the database has {$name}, and baseline is only for one that says nothing. resolve takes each migration by itself, with --applied= or --rolled-back=.";
        $stopped = static fn (string $name): string => "{$name} stopped halfway, so resolve has to settle it first.";

        yield 'it has one more' => ['20260102000000', [1 => []], $has('20260101000000_a')];

        yield 'it has one' => [null, [1 => []], $has('20260101000000_a')];

        yield 'it has two' => [null, [2 => [], 1 => []], $has('20260102000000_a')];

        yield 'it has one that failed to go' => [null, [1 => ['direction' => 'down', 'state' => 'failed']], $has('20260101000000_a')];

        yield 'it has one with no file' => ['20260102000000', [3 => []], $has('20260103000000_a')];

        yield 'one stopped' => ['20260102000000', [1 => ['state' => 'stopped']], $stopped('20260101000000_a')];

        yield 'one was cut short' => [null, [1 => ['state' => 'running']], $stopped('20260101000000_a')];

        yield 'one was not undone as a whole' => ['20260101000000', [1 => ['direction' => 'down', 'state' => 'stopped']], $stopped('20260101000000_a')];
    }

    #[TestWith(['20260101000001'])]
    #[TestWith(['20250101000000'])]
    #[TestWith(['20360101000000'])]
    #[TestWith(['20260103000000'])]
    public function testABaselineEndsAtAMigrationThatHasAFile(string $to): void
    {
        $this->add('20260101000000');
        $this->add('20260102000000');

        $this->expectExceptionObject(new InvalidArgumentException("There is no migration {$to} in the folders."));

        $this->older([3 => ['state' => 'failed']])->baseline(new Version($to));
    }

    #[TestWith([null, 'There is no migration in the folders.'])]
    #[TestWith(['20260101000000', 'There is no migration 20260101000000 in the folders.'])]
    public function testWithNoFileThereIsNothingToSay(?string $to, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));

        $this->older([])->baseline($to === null ? null : new Version($to));
    }

    public function testADatabaseWithNoTableIsNotOlderThanOneThatMakesATable(): void
    {
        $this->add('20260101000000');
        $this->add('20260102000000', body: "yield new RawSql('CREATE TABLE plans (id INT)');");
        $resolver = $this->older([], ['SELECT EXISTS' => 0]);

        $this->assertCount(1, self::found($resolver->baseline(new Version('20260101000000')))->resolutions);

        $this->expectExceptionObject(new RefusedException('The migrations up to 20260102000000 make a table, and the database db-1/app has none. So it does not have all of them.'));

        $resolver->baseline(new Version('20260102000000'));
    }

    public function testABaselineRendersOnlyTheOnesThatItRecords(): void
    {
        $this->add('20260101000000');
        $file = $this->add('20260102000000', body: 'yield 1;');
        $resolver = $this->older([]);

        $this->assertEquals([$file], self::found($resolver->baseline(new Version('20260101000000')))->pending);

        $this->expectExceptionObject(new InvalidMigrationException("{$file->path}, step 1: A step is a builder of a statement, or a RawSql, and this is int."));

        $resolver->baseline(new Version('20260102000000'));
    }

    /** @param string $version of a migration that comes while a person reads, or of the one that was there, which is edited */
    #[TestWith(['20260101000000', '20260101000000', false])]
    #[TestWith(['20260101000000', '20251231000000', false])]
    #[TestWith(['20260101000000', '20260102000000', true])]
    #[TestWith([null, '20260101000000', false])]
    #[TestWith([null, '20260102000000', false])]
    public function testABaselineIsLookedAtAgainForWhatItRecords(?string $to, string $version, bool $isRecorded): void
    {
        $this->add('20260101000000');
        $resolver = $this->older([]);
        $shown = self::found($resolver->baseline($to === null ? null : new Version($to)));
        $this->add($version, body: "yield new RawSql('SELECT 2');");
        $isRecorded || $this->expectException(ChangedPlanException::class);

        $resolver->record($shown);

        $this->assertSame(self::RECORDED, $this->ran());
    }

    public function testABaselineThatSomeoneElseRecordedMeanwhile(): void
    {
        $recorded = self::recorded($this->add('20260101000000'));
        $this->add('20260102000000');
        $resolver = $this->resolver(FakePdo::series([], [], [self::row($recorded)]));
        [$first, $both] = [self::found($resolver->baseline(new Version('20260101000000'))), self::found($resolver->baseline(new Version('20260102000000')))];

        $resolver->record($first);
        $this->assertSame(['lock', 'release'], $this->ran(), 'It says the same.');
        $this->pdo->ran = [];

        try {
            $resolver->record($both);
            $this->fail('It was recorded.');
        } catch (RefusedException) {
            $this->assertSame(['lock', 'release'], $this->ran());
        }
    }

    /** With a part of them there, the others would look as if they never ran. */
    public function testABaselineIsThereAsAWholeOrNotAtAll(): void
    {
        $this->add('20260101000000');
        $this->add('20260102000000');
        $resolver = $this->older([], ['INSERT INTO' => FakePdo::series(7, FakePdo::error('HY000', 1205), 7), 'SHOW WARNINGS' => []]);

        $resolver->record(self::found($resolver->baseline(new Version('20260102000000'))));

        $this->assertSame([1], $this->pauses);
        $this->assertSame(['lock', 'BEGIN', ...self::ADDED, 'start', 'ROLLBACK', 'BEGIN', ...self::ADDED, ...self::ADDED, 'COMMIT', 'release'], $this->ran());
    }

    public function testNoBaselineIsRecordedWhileARunIsGoingOn(): void
    {
        $this->add('20260101000000');

        $this->expectExceptionObject(new BusyException('Another run is going on in db-1/app, so nothing was recorded. It is of deployer, in session 61.'));

        $this->older([], ['SELECT l.' => self::HOLDER])->baseline(null);
    }

    public function testItCanSayNothing(): void
    {
        $this->file('now');
        $this->resolver([]);

        $resolver = new Resolver(new Database(new Connection($this->pdo, 'test'), $policy = $this->policy()), $policy);
        $this->pdo->ran = [];
        $resolver->record(self::found($resolver->plan(new Version(self::VERSION), true)));

        $this->assertSame(self::RECORDED, $this->ran());
    }

    /**
     * @param null|string $downSql what undoes it, where that is not what its file gives
     * @param null|string $release the release that wrote its SQL, where that is not the one that is installed
     */
    private static function recorded(MigrationFile $file, ?string $downSql = null, ?string $release = null): RecordedMigration
    {
        $planned = new PlannedMigration($file, self::target());
        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());

        return new RecordedMigration($recorded->target, $recorded->checksum, $recorded->fileChecksum, $recorded->sql, $downSql ?? $recorded->downSql, $release ?? $recorded->release);
    }

    /** Writes a migration that gives a text, such as the time that it is of. */
    private function file(string $text, ?string $module = null): MigrationFile
    {
        return $this->build("yield new RawSql('SELECT \"{$text}\"');", $module);
    }

    /** Writes a migration with the body of its `up()`, and gives its file as the project has it. */
    private function build(string $body, ?string $module = null): MigrationFile
    {
        return $this->add(self::VERSION, $module, $body);
    }

    /** The same, for any version. Without a body, it gives a statement of its own. */
    private function add(string $version, ?string $module = null, ?string $body = null, ?string $down = null): MigrationFile
    {
        $folder = $module === null ? 'migrations' : "modules/{$module}";

        return new MigrationFile($this->folder->migration($body ?? "yield new RawSql('SELECT \"{$module} {$version}\"');", "{$folder}/{$version}_a.php", down: $down)->path, $module);
    }

    private function policy(): Policy
    {
        return Policy::create()->targets('12.3')->folders("{$this->folder->path}/migrations", "{$this->folder->path}/modules/*")->turnOff(Rule::RightDatabase);
    }

    /**
     * A resolver on a database with some tables, and a history.
     *
     * @param array<int, array<string, null|int|string>>|Closure(): Answer $rows    what the history has, or what it has each time it is read
     * @param array<string, Answer|Closure(): Answer>                      $answers
     * @param list<Rule>                                                   $off     the rules that are off, beside the one of the name
     */
    private function resolver(array|Closure $rows, array $answers = [], array $off = [], ?Policy $policy = null): Resolver
    {
        $this->said = '';
        $this->pauses = [];
        // Of another migration, so that it is not empty.
        $other = self::row(new RecordedMigration(self::target(), 'a', 'b', '{"format":1,"steps":[]}'), ['id' => 1, 'version' => '20250101000000', 'name' => 'other']);
        $this->pdo = new FakePdo('mysql', '12.3.4-MariaDB', $answers + [
            'SELECT CONCAT(' => 'db-1/app',
            'SELECT l.' => [],
            'SELECT GET_LOCK' => 1,
            'SELECT table_comment' => 'rak200/migrations, format 1',
            'SELECT h.*' => $rows instanceof Closure ? $rows : [$other, ...$rows],
            'SELECT EXISTS' => 1,
            'SELECT COALESCE(MAX(batch)' => 9,
            'INSERT INTO `app`.`migrations_history`' => 7,
            'UPDATE `app`.`migrations_history`' => 1,
        ]);
        $policy = ($policy ?? $this->policy())->turnOff(Rule::RightDatabase, ...$off);
        $database = new Database(new Connection($this->pdo, 'test'), $policy);
        $this->pdo->ran = [];

        return new Resolver($database, $policy, function (string $text): void {
            $this->said .= $text;
        }, function (int $seconds): void {
            $this->pauses[] = $seconds;
        });
    }

    /**
     * A resolver on a database that is older than its migrations.
     *
     * @param array<int, array<string, string>>       $last    what the last attempt was, by the day of its version, in the order that they ran in
     * @param array<string, Answer|Closure(): Answer> $answers
     */
    private function older(array $last, array $answers = []): Resolver
    {
        $rows = [];

        foreach ($last as $day => $changes) {
            $rows[] = self::row(new RecordedMigration(self::target(), 'a', 'b', '{"format":1,"steps":[]}'), $changes + ['id' => $day, 'version' => "2026010{$day}000000"]);
        }

        return $this->resolver(static fn (): array => $rows, $answers);
    }

    /** @return list<string> what ran on the server but for what it only asks, in short */
    private function ran(): array
    {
        $ran = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            $said = match (true) {
                str_starts_with($sql, 'SELECT GET_LOCK') => 'lock',
                str_starts_with($sql, 'SELECT RELEASE_LOCK') => 'release',
                str_starts_with($sql, 'CREATE TABLE `app`.`migrations_history`') => 'create',
                str_starts_with($sql, 'INSERT INTO `app`.`migrations_history`') => 'start',
                preg_match('~^UPDATE \S+history\W SET state~', $sql) === 1 => "finish {$values[0]} {$values[1]} {$values[2]}",
                str_starts_with($sql, 'SELECT '), str_starts_with($sql, 'SHOW ') => null,
                default => $sql,
            };

            if ($said !== null) {
                $ran[] = $said;
            }
        }

        return $ran;
    }

    /** @return list<list<null|int|string>> what tells each row that it wrote: which migration, the direction, the run, its SQL, what undoes it, the flags, and the release that wrote the SQL */
    private function written(): array
    {
        $rows = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            if (str_starts_with($sql, 'INSERT INTO `app`.`migrations_history`')) {
                $rows[] = [$values[0], $values[1], $values[2], $values[3], $values[5], $values[6], $values[10], $values[11], $values[19], $values[13]];
            }
        }

        return $rows;
    }

    /**
     * What it found, which the test takes for granted.
     *
     * @template T of Baseline|Resolution
     *
     * @param null|T $found
     *
     * @return T
     */
    private static function found(Baseline|Resolution|null $found): Baseline|Resolution
    {
        return $found ?? self::fail('The history says so already.');
    }

    private static function target(): Target
    {
        return new Target(new MariaDbDialect('12.3.4'));
    }

    /**
     * What the history has of a migration that was applied in the third run, with one statement of two.
     *
     * @param array<string, null|int|string> $changes
     *
     * @return array<string, null|int|string>
     */
    private static function row(RecordedMigration $recorded, array $changes = []): array
    {
        return $changes + [
            'id' => 5,
            'module' => null,
            'version' => self::VERSION,
            'name' => 'a',
            'direction' => 'up',
            'state' => 'done',
            'batch' => 3,
            'checksum' => $recorded->checksum,
            'file_checksum' => $recorded->fileChecksum,
            'dialect' => 'mariadb',
            'dialect_version' => '12.3.4',
            'sql' => $recorded->sql,
            'down_sql' => $recorded->downSql,
            'sql_builder_version' => $recorded->release,
            'statements_total' => 2,
            'statements_done' => 1,
            'error_code' => null,
            'started_at' => '2026-12-26 14:18:40.878583',
            'finished_at' => '2026-12-26 14:18:41.000000',
            'flags' => '[]',
        ];
    }
}
