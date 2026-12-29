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
#[CoversClass(Resolution::class)]
#[CoversClass(Resolver::class)]
final class ResolverTest extends TestCase
{
    private const string VERSION = '20260101000000';

    /** A run of another session, as MariaDB shows it. */
    private const array HOLDER = [['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => null, 'statement' => null, 'seconds' => '0', 'waits' => 0]];

    /** What it writes, with the lock. */
    private const array RECORDED = ['lock', 'BEGIN', 'start', 'finish done 0 0', 'COMMIT', 'release'];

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
        $recorded = ['then' => self::recorded($this->file('then')), 'now' => self::recorded($file = $this->file('now'))];
        $hasFile || unlink($file->path);
        $resolver = $this->resolver($last === null ? [] : [self::row($recorded['then'], $last)]);

        $resolution = $resolver->plan(new Version(self::VERSION), $isApplied);

        $this->assertInstanceOf(Resolution::class, $resolution);
        $this->assertInstanceOf($hasFile ? MigrationFile::class : Attempt::class, $resolution->migration);
        $this->assertSame([$last === null ? null : 5, $isApplied], [$resolution->attempt?->id, $resolution->isApplied]);
        $this->assertEquals($recorded[$row[2]], $resolution->recorded);
        $this->assertSame([], $this->ran(), 'It writes nothing before a person says yes.');

        $resolver->record($resolution);

        $this->assertSame([self::RECORDED, ''], [$this->ran(), $this->said]);
        $this->assertSame(
            [null, self::VERSION, 'a', $row[0], $row[1], $recorded[$row[2]]->checksum, $recorded[$row[2]]->sql, $row[3], '["RightDatabase off","resolve"]'],
            $this->written()
        );
    }

    /** @return iterable<string, array{null|array<string, string>, bool, bool, array{string, int, string, ?string}}> */
    public static function sayings(): iterable
    {
        yield 'cut short, and finished by hand' => [['state' => 'running'], true, true, ['up', 3, 'now', null]];

        yield 'cut short, and undone by hand' => [['state' => 'running'], true, false, ['down', 3, 'then', 'what undoes it']];

        yield 'stopped, and finished by hand' => [['state' => 'stopped'], true, true, ['up', 3, 'now', null]];

        yield 'stopped, and undone by hand' => [['state' => 'stopped'], true, false, ['down', 3, 'then', 'what undoes it']];

        yield 'finished by hand, with its file gone' => [['state' => 'stopped'], false, true, ['up', 3, 'then', 'what undoes it']];

        yield 'undone by hand, with its file gone' => [['state' => 'stopped'], false, false, ['down', 3, 'then', 'what undoes it']];

        yield 'to be undone, and still there' => [['direction' => 'down', 'state' => 'stopped'], true, true, ['up', 3, 'now', null]];

        yield 'to be undone, and not there any more' => [['direction' => 'down', 'state' => 'running'], true, false, ['down', 3, 'then', 'what undoes it']];

        yield 'made by hand, and never run' => [null, true, true, ['up', 9, 'now', null]];

        yield 'made by hand after it failed' => [['state' => 'failed'], true, true, ['up', 9, 'now', null]];

        yield 'made by hand after it was undone, with its file gone' => [['direction' => 'down'], false, true, ['up', 9, 'then', 'what undoes it']];

        yield 'applied, and not there any more' => [[], true, false, ['down', 3, 'then', 'what undoes it']];

        yield 'not undone, and not there any more' => [['direction' => 'down', 'state' => 'failed'], false, false, ['down', 3, 'then', 'what undoes it']];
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
            $this->assertSame('What was shown is not so any more, so nothing was recorded. Someone else settled it, a run was at it, or its file changed.', $error->getMessage());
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

        $this->expectExceptionObject(new RefusedException('The database has tables, and no history of what made them, so nothing says which of these migrations it has already.'));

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

    public function testItCanSayNothing(): void
    {
        $this->file('now');
        $this->resolver([]);

        $resolver = new Resolver(new Database(new Connection($this->pdo, 'test'), $policy = $this->policy()), $policy);
        $this->pdo->ran = [];
        $resolver->record(self::found($resolver->plan(new Version(self::VERSION), true)));

        $this->assertSame(self::RECORDED, $this->ran());
    }

    /** Writes a migration that gives a text, such as the time that it is of. */
    private function file(string $text, ?string $module = null): MigrationFile
    {
        return $this->build("yield new RawSql('SELECT \"{$text}\"');", $module);
    }

    /** Writes a migration with the body of its `up()`, and gives its file as the project has it. */
    private function build(string $body, ?string $module = null): MigrationFile
    {
        $folder = $module === null ? 'migrations' : "modules/{$module}";

        return new MigrationFile($this->folder->migration($body, "{$folder}/" . self::VERSION . '_a.php')->path, $module);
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
     */
    private function resolver(array|Closure $rows, array $answers = []): Resolver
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
        $policy = $this->policy();
        $database = new Database(new Connection($this->pdo, 'test'), $policy);
        $this->pdo->ran = [];

        return new Resolver($database, $policy, function (string $text): void {
            $this->said .= $text;
        }, function (int $seconds): void {
            $this->pauses[] = $seconds;
        });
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

    /** @return list<null|int|string> what tells the row that it wrote: which migration, the direction, the run, its SQL, what undoes it and the flags */
    private function written(): array
    {
        foreach ($this->pdo->ran as [$sql, $values]) {
            if (str_starts_with($sql, 'INSERT INTO `app`.`migrations_history`')) {
                return [$values[0], $values[1], $values[2], $values[3], $values[5], $values[6], $values[10], $values[11], $values[19]];
            }
        }

        $this->fail('It wrote no row.');
    }

    /** What it found, which the test takes for granted. */
    private static function found(?Resolution $resolution): Resolution
    {
        return $resolution ?? self::fail('The history says so already.');
    }

    private static function target(): Target
    {
        return new Target(new MariaDbDialect('12.3.4'));
    }

    private static function recorded(MigrationFile $file): RecordedMigration
    {
        return RecordedMigration::fromPlan(new PlannedMigration($file, self::target()));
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
            'down_sql' => 'what undoes it',
            'statements_total' => 2,
            'statements_done' => 1,
            'error_code' => null,
            'started_at' => '2026-12-26 14:18:40.878583',
            'finished_at' => '2026-12-26 14:18:41.000000',
            'flags' => '[]',
        ];
    }
}
