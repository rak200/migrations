<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Composer\InstalledVersions;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Direction;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\History;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\RecordedSql;
use Rak200\Migrations\Reversal;
use Rak200\Migrations\Rule;
use Rak200\Migrations\State;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use RuntimeException;
use Throwable;

use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function getenv;
use function gethostname;
use function putenv;
use function str_replace;

/**
 * What it asks and runs, and what it makes of the answers. That the servers keep it is for the database
 * group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(History::class)]
final class HistoryTest extends TestCase
{
    private const string MARIADB_READ = 'SELECT h.*, h.started_at AS started_at, h.finished_at AS finished_at FROM `app`.`migrations_history` h WHERE h.id IN (SELECT MAX(id) FROM `app`.`migrations_history` GROUP BY module, version)';

    private const string PGSQL_READ = "SELECT h.*, to_char(h.started_at, 'YYYY-MM-DD HH24:MI:SS.US') AS started_at, to_char(h.finished_at, 'YYYY-MM-DD HH24:MI:SS.US') AS finished_at FROM \"migrations\".\"history\" h WHERE h.id IN (SELECT MAX(id) FROM \"migrations\".\"history\" GROUP BY module, version)";

    private const string MARIADB_START = 'INSERT INTO `app`.`migrations_history` (`module`, `version`, `name`, `direction`, `state`, `batch`, `checksum`, `file_checksum`, `dialect`, `dialect_version`, `sql`, `down_sql`, `runner_version`, `sql_builder_version`, `statements_total`, `statements_done`, `os_user`, `host`, `code_version`, `flags`, started_at, db_user) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), CURRENT_USER) RETURNING id';

    private const string PGSQL_START = "INSERT INTO \"migrations\".\"history\" (\"module\", \"version\", \"name\", \"direction\", \"state\", \"batch\", \"checksum\", \"file_checksum\", \"dialect\", \"dialect_version\", \"sql\", \"down_sql\", \"runner_version\", \"sql_builder_version\", \"statements_total\", \"statements_done\", \"os_user\", \"host\", \"code_version\", \"flags\", started_at, db_user) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, clock_timestamp() AT TIME ZONE 'UTC', CURRENT_USER) RETURNING id";

    private const string MARIADB_ADVANCE = 'UPDATE `app`.`migrations_history` SET statements_done = ? WHERE id = ? AND state = ?';

    private const string MARIADB_PART = 'UPDATE `app`.`migrations_history` SET down_sql = ?, flags = ? WHERE id = ? AND state = ?';

    private const string MARIADB_FINISH = 'UPDATE `app`.`migrations_history` SET state = ?, statements_done = ?, duration_ms = ?, error_code = ?, finished_at = UTC_TIMESTAMP(6) WHERE id = ? AND state = ?';

    private const string PGSQL_FINISH = "UPDATE \"migrations\".\"history\" SET state = ?, statements_done = ?, duration_ms = ?, error_code = ?, finished_at = clock_timestamp() AT TIME ZONE 'UTC' WHERE id = ? AND state = ?";

    /** @var array<string, false|string> */
    private array $environment = [];

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();

        foreach (['LOGNAME', 'USERNAME'] as $name) {
            $this->environment[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        $this->folder->remove();

        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    public function testWithNoTableNothingWasAppliedAndNothingIsMade(): void
    {
        [$history, $pdo] = self::history(Engine::MariaDB);

        $this->assertSame([], $history->attempts());
        $this->assertCount(2, self::ran($pdo));
        $this->assertStringStartsWith('SELECT ', self::ran($pdo)[0][0] . self::ran($pdo)[1][0]);
    }

    public function testItIsMadeOnlyWhenAsked(): void
    {
        [$history, $pdo] = self::history(Engine::PostgreSQL);

        $history->create();

        $this->assertStringContainsString('CREATE TABLE "migrations"."history"', self::ran($pdo)[1][0]);
    }

    public function testItReadsAnAttempt(): void
    {
        $sql = RecordedSql::encode([[new PreparedStatement('INSERT INTO t VALUES (?)', [1.5], offsets: [22])]]);
        [$history] = self::history(Engine::MariaDB, [self::MARIADB_READ => [[
            'id' => 12,
            'module' => 'blog',
            'version' => '20261226120000',
            'name' => 'add_plans',
            'direction' => 'down',
            'state' => 'failed',
            'batch' => 3,
            'checksum' => 'the checksum',
            'file_checksum' => 'the file',
            'dialect' => 'mariadb',
            'dialect_version' => '12.3.9',
            'sql' => $sql,
            'down_sql' => 'what undoes it',
            'sql_builder_version' => '0.20.0',
            'statements_total' => 5,
            'statements_done' => 4,
            'error_code' => '1205',
            'started_at' => '2026-12-26 14:18:40.878583',
            'finished_at' => '2026-12-26 14:18:41.000000',
            'flags' => '["NoDrop off","resolve"]',
        ]]]);

        $this->assertEquals([new Attempt(
            12,
            'blog',
            new Version('20261226120000'),
            'add_plans',
            Direction::Down,
            State::Failed,
            3,
            new RecordedMigration(new Target(new MariaDbDialect('12.3.9')), 'the checksum', 'the file', $sql, 'what undoes it', '0.20.0'),
            5,
            4,
            '1205',
            new DateTimeImmutable('2026-12-26 14:18:40.878583', new DateTimeZone('UTC')),
            new DateTimeImmutable('2026-12-26 14:18:41', new DateTimeZone('UTC')),
            ['NoDrop off', 'resolve']
        )], $history->attempts());
    }

    public function testItReadsAnAttemptThatIsRunningOnPostgreSql(): void
    {
        [$history] = self::history(Engine::PostgreSQL, [self::PGSQL_READ => [self::row(['module' => null, 'state' => 'running', 'finished_at' => null, 'dialect' => 'pgsql', 'dialect_version' => '18.7'])]]);

        $attempt = $history->attempts()[0];

        $this->assertSame([null, State::Running, null, null, null, []], [$attempt->module, $attempt->state, $attempt->finishedAt, $attempt->errorCode, $attempt->recorded->downSql, $attempt->flags]);
        $this->assertEquals(new Target(new PostgresDialect('18.7')), $attempt->recorded->target);
    }

    /**
     * As in a row that someone wrote by hand.
     *
     * @param list<string> $read
     */
    #[TestWith(['null', []])]
    #[TestWith(['"resolve"', ['resolve']])]
    public function testFlagsThatAreNoListAreReadAsOne(string $flags, array $read): void
    {
        [$history] = self::history(Engine::MariaDB, [self::MARIADB_READ => [self::row(['flags' => $flags])]]);

        $this->assertSame($read, $history->attempts()[0]->flags);
    }

    public function testTheyComeInTheOrderTheyWereAppliedIn(): void
    {
        [$history] = self::history(Engine::MariaDB, [self::MARIADB_READ => [
            self::row(['id' => 1, 'batch' => 10, 'version' => '20261226120004']),
            self::row(['id' => 2, 'batch' => 9, 'version' => '20261226120002', 'module' => 'shop']),
            self::row(['id' => 3, 'batch' => 9, 'version' => '20261226120002', 'module' => 'Shop']),
            self::row(['id' => 4, 'batch' => 9, 'version' => '20261226120002', 'module' => null]),
            self::row(['id' => 5, 'batch' => 9, 'version' => '20261226120003']),
            // Late, so applied after versions that are newer.
            self::row(['id' => 6, 'batch' => 11, 'version' => '20261226120001']),
            // Settled by hand, long after the run it was part of.
            self::row(['id' => 7, 'batch' => 2, 'version' => '20261226120000']),
        ]]);

        $this->assertSame([7, 4, 3, 2, 5, 1, 6], array_map(static fn (Attempt $attempt): int => $attempt->id, $history->attempts()));
    }

    #[DataProvider('servers')]
    public function testTheServerOfThenIsReadAsThePolicyAndTheBuilderAllow(string $engine, string $version, Target $target): void
    {
        [$history] = self::history(Engine::MariaDB, [self::MARIADB_READ => [self::row(['dialect' => $engine, 'dialect_version' => $version])]], SchemaNames::Database, uuids: UuidStorage::Native);

        $this->assertEquals($target, $history->attempts()[0]->recorded->target);
    }

    /** @return iterable<string, array{string, string, Target}> */
    public static function servers(): iterable
    {
        yield 'MariaDB' => ['mariadb', '12.3.1', new Target(new MariaDbDialect('12.3.1', SchemaNames::Database, UuidStorage::Native))];

        yield 'a MariaDB that is not taken any more' => ['mariadb', '11.8.9', new Target(new MariaDbDialect('12.3', SchemaNames::Database, UuidStorage::Native))];

        yield 'the oldest PostgreSQL' => ['pgsql', '18', new Target(new PostgresDialect('18'))];

        yield 'a PostgreSQL that is not taken any more' => ['pgsql', '9.6.24', new Target(new PostgresDialect('18'))];
    }

    public function testAMariaDbReadFromAnotherEngineIsTheUsualOne(): void
    {
        [$history] = self::history(Engine::PostgreSQL, [self::PGSQL_READ => [self::row(['dialect' => 'mariadb', 'dialect_version' => '12.3.4'])]], SchemaNames::Database, uuids: UuidStorage::Native);

        $this->assertEquals(new Target(new MariaDbDialect('12.3.4')), $history->attempts()[0]->recorded->target);
    }

    /** @param array<string, string> $changes */
    #[DataProvider('unreadable')]
    public function testItSaysWhichRowCannotBeRead(array $changes, string $reason): void
    {
        [$history] = self::history(Engine::MariaDB, [self::MARIADB_READ => [self::row($changes + ['id' => 31])]]);

        try {
            $history->attempts();
            $this->fail('It was read.');
        } catch (HistoryException $error) {
            $this->assertStringStartsWith('Row 31 of the history `app`.`migrations_history` cannot be read. ', $error->getMessage());
            $this->assertStringContainsString($reason, $error->getMessage());
            $this->assertInstanceOf(Throwable::class, $error->getPrevious());
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function unreadable(): iterable
    {
        yield 'a version' => [['version' => "1\x1B[2K"], "'1\\u{1B}[2K' is not."];

        yield 'a direction' => [['direction' => 'left'], '"left" is not a valid backing value'];

        yield 'a state' => [['state' => 'ok'], '"ok" is not a valid backing value'];

        yield 'an engine' => [['dialect' => 'mysql'], '"mysql" is not a valid backing value'];

        yield 'the flags' => [['flags' => 'none'], 'Syntax error'];
    }

    /** @param list<string> $statements */
    #[DataProvider('makers')]
    public function testItRefusesADatabaseWhereNothingIsLeft(Engine $engine, array $statements): void
    {
        [$history] = self::history($engine, [self::read($engine) => [
            self::row(['version' => '20261226120000']),
            self::row(['version' => '20261226120001'] + self::recorded(...$statements)),
        ]], others: false);

        $name = $engine === Engine::MariaDB ? '`app`.`migrations_history`' : '"migrations"."history"';

        $this->expectExceptionObject(new HistoryException(<<<TEXT
            The history {$name} says that migrations made tables, and the database db-1/app has none. They were removed, or the database was created again, and the history stayed. If it is meant to be empty, remove the history too:

              DROP TABLE {$name};
            TEXT));

        $history->attempts();
    }

    /** @return iterable<string, array{Engine, list<string>}> */
    public static function makers(): iterable
    {
        yield 'a table' => [Engine::MariaDB, ['CREATE TABLE plans (id INT)']];

        yield 'a table after something else' => [Engine::MariaDB, ['SET @a = 1', "create  or replace /* new */ table\nplans (id INT)"]];

        yield 'a table on PostgreSQL' => [Engine::PostgreSQL, ['CREATE UNLOGGED TABLE plans (id INT)']];

        yield 'one of another server' => [Engine::PostgreSQL, ['CREATE FOREIGN TABLE plans (id INT) SERVER other']];
    }

    /** @param array<string, string> $changes */
    #[DataProvider('makersOfNoTable')]
    public function testItTakesADatabaseWhereNoTableIsMissing(array $changes): void
    {
        [$history] = self::history(Engine::PostgreSQL, [self::PGSQL_READ => [self::row($changes + ['dialect' => 'pgsql', 'dialect_version' => '18.7'])]], others: false);

        $this->assertCount(1, $history->attempts());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function makersOfNoTable(): iterable
    {
        yield 'only a function, which could make one' => [self::recorded('CREATE FUNCTION make() RETURNS void LANGUAGE sql AS $$ CREATE TABLE plans (id INT) $$')];

        yield 'only one that goes with the session' => [self::recorded('CREATE TEMPORARY TABLE plans (id INT)')];

        yield 'one that was undone' => [['direction' => 'down'] + self::recorded('CREATE TABLE plans (id INT)')];

        yield 'one that failed' => [['state' => 'failed'] + self::recorded('CREATE TABLE plans (id INT)')];
    }

    public function testItTakesADatabaseWithAnyTable(): void
    {
        [$history] = self::history(Engine::MariaDB, [self::MARIADB_READ => [self::row(self::recorded('CREATE TABLE plans (id INT)'))]]);

        $this->assertCount(1, $history->attempts());
    }

    #[DataProvider('lacks')]
    public function testADatabaseWithNoTableLacksWhatMakesOne(string $statement, bool $others, bool $lacks, int $asked): void
    {
        [$history, $pdo] = self::history(Engine::MariaDB, others: $others);
        $recorded = static fn (string $sql): RecordedMigration => new RecordedMigration(new Target(new MariaDbDialect('12.3.4')), 'a', 'b', self::recorded('SET @a = 1', $sql)['sql']);

        $this->assertSame($lacks, $history->lacksTablesOf($recorded('SET @b = 1'), $recorded($statement), $recorded($statement)));
        $this->assertCount($asked, self::ran($pdo), 'It asks once, for however many there are.');
    }

    /** @return iterable<string, array{string, bool, bool, int}> */
    public static function lacks(): iterable
    {
        yield 'it makes one' => ['CREATE TABLE plans (id INT)', false, true, 1];

        yield 'it makes none' => ['CREATE FUNCTION one() RETURNS INT RETURN 1', false, false, 0];

        yield 'there is one' => ['CREATE TABLE plans (id INT)', true, false, 1];
    }

    #[DataProvider('engines')]
    public function testTablesThatNoHistoryTellsOfAreADoubt(Engine $engine): void
    {
        [$history, $pdo] = self::history($engine);

        $this->assertSame('The database has tables, and no history of what made them, so nothing says which of these migrations it has already. baseline records that: --to= takes the version of the last one that it has, or none.', $history->doubt([]));
        $this->assertCount(1, self::ran($pdo));
    }

    #[DataProvider('engines')]
    public function testWithNoTableWhereANewOneWouldGoThereIsNoDoubt(Engine $engine): void
    {
        [$history, $pdo] = self::history($engine, others: false);

        $this->assertNull($history->doubt([]));
        $this->assertCount(2, self::ran($pdo), 'It looks for no other history.');
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    /**
     * @param list<array<string, null|int|string>> $rows what the other history has
     */
    #[DataProvider('doubts')]
    public function testAnotherHistoryWithTheSameMigrationIsADoubt(array $rows, bool $isDoubt): void
    {
        $history = self::beside(['old_history' => $rows]);

        $this->assertSame(
            $isDoubt ? 'The history `app`.`migrations_history` has nothing, and `app`.`old_history`, in the same database, says that blog/20261226120000_add_plans ran, with the same SQL. If that was the history of this project, its migrations would all run again. Say in the policy where it is, with history(), or move the table. If it was not, baseline records which ones ran here: --to= takes the version of the last one, or none.' : null,
            $history->doubt([$this->addPlans('shop'), $this->addPlans('blog')])
        );
    }

    /** @return iterable<string, array{list<array<string, null|int|string>>, bool}> */
    public static function doubts(): iterable
    {
        $same = self::plans('INT');

        yield 'it ran there' => [[self::row(['version' => '20250101000000']), self::row($same)], true];

        yield 'it was to be undone there, and that failed' => [[self::row($same + ['direction' => 'down', 'state' => 'failed'])], true];

        yield 'nothing did' => [[], false];

        yield 'another did, with that name' => [[self::row(self::plans('BIGINT'))], false];

        yield 'it did with another name' => [[self::row($same + ['name' => 'plans'])], false];

        yield 'it did in another module' => [[self::row($same + ['module' => 'wiki'])], false];

        yield 'it failed there' => [[self::row($same + ['state' => 'failed'])], false];

        yield 'it was undone there' => [[self::row($same + ['direction' => 'down'])], false];
    }

    /** As when the history of a project moves, and what wrote its SQL is another release. */
    public function testAnotherHistoryWithSqlThatTheProjectAcceptsIsADoubtToo(): void
    {
        $rows = [self::row(self::plans('INT NULL'))];
        $files = [$this->addPlans('blog')];

        $this->assertNull(self::beside(['old_history' => $rows])->doubt($files));

        $policy = $this->folder->accepting(self::plans('INT NULL')['checksum'], self::plans('INT')['checksum'], "->targets('12.3')->folders('blog')->turnOff(Rak200\\Migrations\\Rule::RightDatabase)");

        $this->assertStringContainsString('says that blog/20261226120000_add_plans ran, with the same SQL.', (string) self::beside(['old_history' => $rows], $policy)->doubt($files));
    }

    /** Any other such migration gives the same. */
    public function testOneWithNoStatementIsNoDoubt(): void
    {
        $file = new MigrationFile($this->folder->migration('return [];', 'blog/20261226120000_add_plans.php')->path, 'blog');
        $none = ['sql' => RecordedSql::encode([]), 'checksum' => RecordedSql::checksum([])];

        $this->assertNull(self::beside(['old_history' => [self::row($none)]])->doubt([$file]));
    }

    /** @param list<array<string, null|int|string>>|PDOException $rows */
    #[DataProvider('unreadableOthers')]
    public function testAnotherHistoryThatCannotBeReadIsPassedOver(array|PDOException $rows): void
    {
        $same = self::row(self::plans('INT'));

        $this->assertNull(self::beside(['other_history' => $rows])->doubt([$this->addPlans('blog')]));
        $this->assertStringContainsString('`app`.`old_history`', (string) self::beside(['other_history' => $rows, 'old_history' => [$same]])->doubt([$this->addPlans('blog')]));
    }

    /** @return iterable<string, array{list<array<string, null|int|string>>|PDOException}> */
    public static function unreadableOthers(): iterable
    {
        yield 'the server refuses' => [self::error('42000', 1142)];

        yield 'a row that someone wrote' => [[self::row(['state' => 'ok'])]];

        yield 'the SQL of a newer release' => [[self::row(['sql' => '{"format":2,"steps":[]}'])]];
    }

    public function testARunHasTheNumberAfterTheLast(): void
    {
        [$history, $pdo] = self::history(Engine::PostgreSQL, [$sql = 'SELECT COALESCE(MAX(batch), 0) + 1 FROM "migrations"."history"' => 5]);

        $this->assertSame(5, $history->nextBatch());
        $this->assertSame([[$sql, []]], self::ran($pdo));
    }

    public function testItAddsAnAttemptThatIsRunning(): void
    {
        putenv('LOGNAME=deployer');
        putenv('USERNAME=other');
        [$history, $pdo] = self::history(Engine::MariaDB, [self::MARIADB_START => 7]);
        $sql = RecordedSql::encode([[new PreparedStatement('SELECT 1', []), new PreparedStatement('SELECT 2', [])], [new PreparedStatement('SELECT 3', [])]]);
        $recorded = new RecordedMigration(new Target(new MariaDbDialect('12.3.4')), 'the checksum', 'the file', $sql, 'what undoes it', '0.20.0');

        $this->assertSame(7, $history->start(new MigrationFile('blog/20261226120000_add_plans.php', 'blog'), Direction::Up, 3, $recorded, ['--allow-out-of-order=20261226120000', 'more']));
        $this->assertSame([[self::MARIADB_START, [
            'blog',
            '20261226120000',
            'add_plans',
            'up',
            'running',
            3,
            'the checksum',
            'the file',
            'mariadb',
            '12.3.4',
            $sql,
            'what undoes it',
            InstalledVersions::getPrettyVersion('rak200/migrations'),
            // Of the release that wrote the SQL, and not of the one that is installed.
            '0.20.0',
            3,
            0,
            'deployer',
            gethostname(),
            'a25fcd5',
            '["NoDrop off","RightDatabase off","--allow-out-of-order=20261226120000","more"]',
        ]]], self::ran($pdo));
    }

    /** @param int $total how many statements undo it. One applied it */
    #[TestWith([null, 0])]
    #[TestWith(['{"format":1,"transaction":true,"erases":false,"steps":[[{"sql":"SELECT 2","parameters":[]},{"sql":"SELECT 3","parameters":[]}]]}', 2])]
    public function testItAddsAnAttemptToUndoAnEarlierOne(?string $downSql, int $total): void
    {
        putenv('LOGNAME');
        putenv('USERNAME');
        [$history, $pdo] = self::history(Engine::PostgreSQL, [self::PGSQL_START => 8, self::PGSQL_READ => [self::row(['name' => 'gone', 'down_sql' => $downSql, 'sql_builder_version' => '0.19.1'])]]);
        $attempt = $history->attempts()[0];

        $this->assertSame(8, $history->start($attempt, Direction::Down, 4, $attempt->recorded));

        $values = self::ran($pdo)[3][1];

        $this->assertSame(['blog', '20261226120000', 'gone', 'down'], array_slice($values, 0, 4));
        $this->assertSame([$downSql, '0.19.1', $total, '["NoDrop off","RightDatabase off"]'], [$values[11], $values[13], $values[14], $values[19]]);
        $this->assertNull($values[16], 'Nobody said who it is.');
    }

    public function testItSaysWhoRunsItOnWindows(): void
    {
        putenv('LOGNAME');
        putenv('USERNAME=deployer');
        [$history, $pdo] = self::history(Engine::MariaDB, [self::MARIADB_START => 9]);

        $history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, new RecordedMigration(new Target(new MariaDbDialect('12.3.4')), 'a', 'b', RecordedSql::encode([])));

        $this->assertSame('deployer', self::ran($pdo)[0][1][16]);
    }

    public function testItSaysHowFarAnAttemptGot(): void
    {
        [$history, $pdo] = self::history(Engine::MariaDB, [self::MARIADB_ADVANCE => 1]);

        $history->advance(12, 2);

        $this->assertSame([[self::MARIADB_ADVANCE, [2, 12, 'running']]], self::ran($pdo));
    }

    /** What undoes the steps that ran is there instead of what undoes all of them, and the other flags stay. */
    #[DataProvider('parts')]
    public function testItSaysThatAnAttemptStoppedBetweenTwoSteps(Engine $engine, string $sql): void
    {
        [$history, $pdo] = self::history($engine, [$sql => 1]);

        $history->betweenSteps(12, new Reversal([[new PreparedStatement('DROP TABLE a', [])]], false, true), ['--allow-out-of-order=20261226120000', 'more']);
        $history->betweenSteps(13, new Reversal());

        $this->assertSame([
            [$sql, ['{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"DROP TABLE a","parameters":[]}]]}', '["NoDrop off","RightDatabase off","--allow-out-of-order=20261226120000","more","between steps"]', 12, 'running']],
            [$sql, [RecordedSql::encodeReversal(new Reversal()), '["NoDrop off","RightDatabase off","between steps"]', 13, 'running']],
        ], self::ran($pdo));
    }

    /** @return iterable<string, array{Engine, string}> */
    public static function parts(): iterable
    {
        yield 'on MariaDB' => [Engine::MariaDB, self::MARIADB_PART];

        yield 'on PostgreSQL' => [Engine::PostgreSQL, 'UPDATE "migrations"."history" SET down_sql = ?, flags = ? WHERE id = ? AND state = ?'];
    }

    /** @param list<null|int|string> $values */
    #[DataProvider('ends')]
    public function testItSaysHowAnAttemptEnded(Engine $engine, ?Throwable $error, bool $stopped, array $values): void
    {
        $sql = $engine === Engine::MariaDB ? self::MARIADB_FINISH : self::PGSQL_FINISH;
        [$history, $pdo] = self::history($engine, [$sql => 1]);

        $history->finish(12, 5, 1234, $error, $stopped);

        $this->assertSame([[$sql, [...$values, 12, 'running']]], self::ran($pdo));
    }

    /** @return iterable<string, array{Engine, ?Throwable, bool, list<null|int|string>}> */
    public static function ends(): iterable
    {
        yield 'done' => [Engine::MariaDB, null, false, ['done', 5, 1234, null]];

        yield 'an error of MariaDB' => [Engine::MariaDB, self::error('HY000', 1205), false, ['failed', 5, 1234, '1205']];

        yield 'an error of PostgreSQL' => [Engine::PostgreSQL, self::error('55P03', 7), false, ['failed', 5, 1234, '55P03']];

        yield 'an error that left something' => [Engine::MariaDB, self::error('22003', 1264), true, ['stopped', 5, 1234, '1264']];

        yield 'an error of PDO, which has no code' => [Engine::MariaDB, new PDOException('There is no active transaction'), false, ['failed', 5, 1234, null]];

        yield 'an error of PHP' => [Engine::MariaDB, new RuntimeException('no', 1205), true, ['stopped', 5, 1234, null]];
    }

    public function testAnAttemptThatFailedLeftNothingUnlessItIsSaid(): void
    {
        [$history, $pdo] = self::history(Engine::MariaDB, [self::MARIADB_FINISH => 1]);

        $history->finish(12, 0, 5, self::error('42S01', 1050));

        $this->assertSame('failed', self::ran($pdo)[0][1][0]);
    }

    #[DataProvider('changes')]
    public function testItRefusesToChangeAnAttemptThatIsNotRunning(string $sql, string $change): void
    {
        [$history] = self::history(Engine::MariaDB, [$sql => 0]);

        $this->expectExceptionObject(new HistoryException('The history `app`.`migrations_history` has no attempt 12 that is running, so how it went on is not recorded.'));

        match ($change) {
            'advance' => $history->advance(12, 1),
            'part' => $history->betweenSteps(12, new Reversal()),
            default => $history->finish(12, 1, 5),
        };
    }

    /** @return iterable<string, array{string, string}> */
    public static function changes(): iterable
    {
        yield 'how far it got' => [self::MARIADB_ADVANCE, 'advance'];

        yield 'where it stopped' => [self::MARIADB_PART, 'part'];

        yield 'how it ended' => [self::MARIADB_FINISH, 'finish'];
    }

    /** @return array{sql: string, checksum: string} what is recorded of a migration that made a table */
    private static function plans(string $type): array
    {
        $steps = [[new PreparedStatement("CREATE TABLE plans (id {$type})", [])]];

        return ['sql' => RecordedSql::encode($steps), 'checksum' => RecordedSql::checksum($steps)];
    }

    /** A migration of a module, which makes a table. */
    private function addPlans(string $module): MigrationFile
    {
        return new MigrationFile($this->folder->migration("yield new RawSql('CREATE TABLE plans (id INT)');", "{$module}/20261226120000_add_plans.php")->path, $module);
    }

    /**
     * The history of a project whose database has tables, and other histories beside it.
     *
     * @param non-empty-array<string, list<array<string, null|int|string>>|PDOException> $others the rows of each one, by the name of its table
     */
    private static function beside(array $others, ?Policy $policy = null): History
    {
        $answers = ['SELECT table_schema AS place' => array_map(static fn (string $name): array => ['place' => 'app', 'name' => $name], array_keys($others))];

        foreach ($others as $name => $rows) {
            $answers[str_replace('migrations_history', $name, self::MARIADB_READ)] = $rows;
        }

        // It has no table that is older than those histories.
        return self::history(Engine::MariaDB, $answers + ["SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_type IN ('BASE TABLE', 'SYSTEM VERSIONED') AND table_schema = ? AND NOT (" => false], policy: $policy)[0];
    }

    private static function read(Engine $engine): string
    {
        return $engine === Engine::MariaDB ? self::MARIADB_READ : self::PGSQL_READ;
    }

    private static function error(string $state, int $number): PDOException
    {
        $error = new PDOException("SQLSTATE[{$state}]: Duplicate entry 'someone@example.com'");
        $error->errorInfo = [$state, $number, "Duplicate entry 'someone@example.com'"];

        return $error;
    }

    /**
     * @param array<string, null|int|string> $changes
     *
     * @return array<string, null|int|string>
     */
    private static function row(array $changes): array
    {
        return $changes + self::recorded('SELECT 1') + [
            'id' => 1,
            'module' => 'blog',
            'version' => '20261226120000',
            'name' => 'add_plans',
            'direction' => 'up',
            'state' => 'done',
            'batch' => 1,
            'checksum' => 'a',
            'file_checksum' => 'b',
            'dialect' => 'mariadb',
            'dialect_version' => '12.3.4',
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

    /** @return array{sql: string} */
    private static function recorded(string ...$statements): array
    {
        return ['sql' => RecordedSql::encode([array_map(static fn (string $sql): PreparedStatement => new PreparedStatement($sql, []), array_values($statements))])];
    }

    /**
     * @param array<string, Answer> $answers
     * @param bool                  $others  whether the database has other tables
     *
     * @return array{History, FakePdo}
     */
    private static function history(Engine $engine, array $answers = [], SchemaNames $schemas = SchemaNames::Prefix, bool $others = true, UuidStorage $uuids = UuidStorage::Binary, ?Policy $policy = null): array
    {
        $policy ??= Policy::create()->targets('12.3', '18', $schemas, $uuids)->turnOff(Rule::RightDatabase, Rule::NoDrop)->codeVersion('a25fcd5');
        [$driver, $version, $read, $comment] = match ($engine) {
            Engine::MariaDB => ['mysql', '12.3.4-MariaDB-ubu2404', self::MARIADB_READ, 'SELECT table_comment'],
            Engine::PostgreSQL => ['pgsql', '18.7', self::PGSQL_READ, 'SELECT COALESCE(obj_description('],
        };
        $pdo = new FakePdo($driver, $version, $answers + [
            'SELECT CONCAT(' => 'db-1/app',
            $comment => isset($answers[$read]) ? 'rak200/migrations, format 1' : false,
            'SELECT EXISTS (' => $others,
        ]);

        return [new History(new Database(new Connection($pdo, 'test'), $policy), $policy), $pdo];
    }

    /** @return list<array{string, list<null|int|string>}> what ran since the connection was set */
    private static function ran(FakePdo $pdo): array
    {
        return array_slice($pdo->ran, $pdo->getAttribute(FakePdo::ATTR_DRIVER_NAME) === 'mysql' ? 4 : 3);
    }
}
