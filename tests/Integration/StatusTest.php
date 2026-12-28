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
use Rak200\Migrations\Direction;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\History;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;

use function array_values;
use function count;
use function explode;
use function fclose;
use function fgets;
use function getenv;
use function implode;
use function is_resource;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function unlink;
use function usleep;

/**
 * What `status` says of a database, by what the server has.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers answer; what is made of the answers is the unit suite's
#[Group('database')]
final class StatusTest extends DatabaseTestCase
{
    /** The database that a test makes. On MariaDB it can make another too, with `_migrations` after the name. */
    private const string DATABASE = 'migrations_status';

    /** A user who can read that database, and nothing else. */
    private const string READER = 'migrations_reader';

    /** The engine of the test, once it made the database there. */
    private ?Engine $engine = null;

    /** @var null|array{resource, resource} a runner, and what it reads */
    private ?array $runner = null;

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        $this->folder->mkdir('migrations');
    }

    protected function tearDown(): void
    {
        if ($this->runner !== null) {
            proc_terminate($this->runner[0], 9);
            fclose($this->runner[1]);
            proc_close($this->runner[0]);
        }

        $this->folder->remove();

        if ($this->engine !== null) {
            $administrator = $this->administrator($this->engine);

            foreach ([self::DATABASE, self::DATABASE . '_migrations'] as $database) {
                // FORCE ends the connections that the test still has.
                $administrator->exec("DROP DATABASE IF EXISTS {$database}" . ($this->engine === Engine::PostgreSQL ? ' WITH (FORCE)' : ''));
            }

            $administrator->exec('DROP USER IF EXISTS ' . self::READER);
        }
    }

    #[DataProvider('engines')]
    public function testItSaysWhereEachMigrationStands(Engine $engine): void
    {
        $this->make($engine);
        $this->apply($this->file('00_plans', 'CREATE TABLE plans (id INT)'));
        $this->apply($this->file('01_edited', 'CREATE TABLE a (id INT)'));
        $this->file('01_edited', 'CREATE TABLE a (id BIGINT)');
        $this->apply($gone = $this->file('02_gone', 'CREATE TABLE b (id INT)'));
        $this->apply($lost = $this->file('03_lost', 'CREATE TABLE c (id INT)'));
        unlink($gone->path);
        unlink($lost->path);
        $this->file('04_late', 'CREATE TABLE d (id INT)');
        $this->apply($this->file('05_halfway', 'CREATE TABLE e (id INT)', 'CREATE TABLE plans (id INT)'));
        $this->apply($this->file('06_cut', 'CREATE TABLE f (id INT)'), isCut: true);
        $this->apply($this->file('07_again', 'CREATE TABLE plans (id INT)'));
        $this->file('08_moved', 'CREATE TABLE b (id INT)');
        $this->apply($this->file('09_newest', 'CREATE TABLE g (id INT)'));
        $this->file('10_new', 'CREATE TABLE h (id INT)');
        $code = $engine === Engine::MariaDB ? '1050' : '42P07';

        [$ended, $out] = $this->type();
        [$table, $rest] = explode("\n\n", explode("\n\n", $out, 2)[1], 2);

        $this->assertSame(<<<TEXT
            applied  YYYY-MM-DD HH:MM UTC  20260101000000_plans
            edited   YYYY-MM-DD HH:MM UTC  20260101000001_edited
            missing  YYYY-MM-DD HH:MM UTC  20260101000002_gone
            missing  YYYY-MM-DD HH:MM UTC  20260101000003_lost
            late                           20260101000004_late
            stopped  YYYY-MM-DD HH:MM UTC  20260101000005_halfway
            stopped  YYYY-MM-DD HH:MM UTC  20260101000006_cut
            late     YYYY-MM-DD HH:MM UTC  20260101000007_again (failed, with the error {$code})
            renamed                        20260101000008_moved
            applied  YYYY-MM-DD HH:MM UTC  20260101000009_newest
            pending                        20260101000010_new
            TEXT, $table);
        $this->assertStringContainsString("\n  20260101000003_lost\n\nEither", $rest);
        $this->assertStringContainsString("\nerror: 20260101000005_halfway stopped halfway: it failed with the error {$code}. It ran 1 of 2 statements, and the next one can have left something. ", $rest);
        $this->assertStringContainsString("\nerror: 20260101000006_cut stopped halfway: it began at YYYY-MM-DD HH:MM UTC, and nothing says that it ended. It ran 0 of 1 statements, and the next one can have run too. ", $rest);
        $this->assertStringEndsWith("\n\nMigrations: 11. Pending: 4. Warnings: 1. Errors: 6.\n", $rest);
        $this->assertSame([ExitCode::Done, ExitCode::Failed], [$ended, $this->type('--check')[0]]);
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    #[DataProvider('engines')]
    public function testItWritesNothingAndNeedsOnlyToRead(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $password = $administrator->quote((string) getenv('TEST_DATABASE_PASSWORD'));
        $administrator->exec('CREATE USER ' . self::READER . ($engine === Engine::MariaDB ? ' IDENTIFIED BY ' : ' PASSWORD ') . $password);
        $engine === Engine::PostgreSQL || $administrator->exec('GRANT SELECT ON ' . self::DATABASE . '.* TO ' . self::READER);
        $files = [$this->file('00_a', 'CREATE TABLE a (id INT)'), $this->file('01_b', 'CREATE TABLE b (id INT)')];

        $this->assertSame(ExitCode::Pending, $this->type('--check', user: self::READER)[0]);
        $this->assertSame([[], []], $this->state());

        $this->apply($files[0]);
        $engine === Engine::MariaDB || $administrator->exec('GRANT USAGE ON SCHEMA migrations TO ' . self::READER . '; GRANT SELECT ON migrations.history TO ' . self::READER);
        $before = $this->state();

        $this->assertSame(ExitCode::Pending, $this->type('--check', user: self::READER)[0]);
        $this->assertSame($before, $this->state());

        $this->apply($files[1]);

        $this->assertSame(ExitCode::Done, $this->type('--check', user: self::READER)[0]);
    }

    /** The runner dies while its statement waits on the server, which goes on with it. */
    #[DataProvider('engines')]
    public function testARunThatDiesIsToldFromOneThatGoesOn(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $this->apply($this->file('00_plans', 'CREATE TABLE plans (id INT)'));
        $file = $this->file('01_name', 'ALTER TABLE plans ADD COLUMN name VARCHAR(20)');
        $report = $this->administrator($engine, self::DATABASE);
        $report->beginTransaction();
        $report->query('SELECT id FROM plans');
        $busy = [ExitCode::Busy, "SERVER/migrations_status, test. A run is going on, so this can change at any moment.\n\n", match ($engine) {
            Engine::MariaDB => 'running  YYYY-MM-DD HH:MM UTC  20260101000001_name',
            // Its row is in the transaction of the migration, and nobody else sees it.
            Engine::PostgreSQL => 'pending                        20260101000001_name',
        }];

        $this->start($file);
        $waits = fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE state = 'Waiting for table metadata lock'",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1];
        $this->assertTrue(self::soon($waits));
        $this->assertSame($busy, $this->last('--check'));

        $this->assertNotNull($this->runner);
        proc_terminate($this->runner[0], 9);
        $this->assertTrue(self::soon(fn (): bool => $this->runner !== null && !proc_get_status($this->runner[0])['running']));
        $this->assertSame($busy, $this->last('--check'), 'The server is still at it.');

        $report->commit();
        $this->assertTrue(self::soon(fn (): bool => $this->type('--check')[0] !== ExitCode::Busy));
        $this->assertSame([match ($engine) {
            Engine::MariaDB => ExitCode::Failed,
            Engine::PostgreSQL => ExitCode::Pending,
        }, "SERVER/migrations_status, test\n\n", match ($engine) {
            Engine::MariaDB => 'stopped  YYYY-MM-DD HH:MM UTC  20260101000001_name',
            Engine::PostgreSQL => 'pending                        20260101000001_name',
        }], $this->last('--check'));

        // On MariaDB the statement did run, with nobody left to say so.
        $columns = self::values($report, "SELECT column_name FROM information_schema.columns WHERE table_name = 'plans' AND table_schema IN ('public', 'migrations_status') ORDER BY ordinal_position");
        $this->assertSame($engine === Engine::MariaDB ? ['id', 'name'] : ['id'], $columns);
    }

    /** @param string $sql what makes tables with no migration */
    #[DataProvider('tables')]
    public function testTablesWithNoHistoryStopWhatIsPending(Engine $engine, string $sql, ExitCode $code, string $calls = ''): void
    {
        $this->make($engine);
        $database = $this->administrator($engine, self::DATABASE);
        $database->exec($sql);

        $this->assertSame(ExitCode::Done, $this->type('--check', calls: $calls)[0], 'Nothing is pending.');

        $this->file('00_a', 'CREATE TABLE a (id INT)');

        $this->assertSame($code, $this->type('--check', calls: $calls)[0]);
    }

    /** @return iterable<string, array{0: Engine, 1: string, 2: ExitCode, 3?: string}> */
    public static function tables(): iterable
    {
        yield 'MariaDB' => [Engine::MariaDB, 'CREATE TABLE plans (id INT)', ExitCode::Failed];

        yield 'MariaDB, with a table that keeps its old rows' => [Engine::MariaDB, 'CREATE TABLE plans (id INT) WITH SYSTEM VERSIONING', ExitCode::Failed];

        yield 'MariaDB, with a view' => [Engine::MariaDB, 'CREATE VIEW plans AS SELECT 1 AS id', ExitCode::Pending];

        yield 'MariaDB, with the history of another project' => [Engine::MariaDB, "CREATE TABLE plans (id INT); CREATE TABLE blog_history (id INT) COMMENT = 'rak200/migrations, format 1'", ExitCode::Pending];

        yield 'MariaDB, with that history in a database of its own' => [Engine::MariaDB, "CREATE TABLE plans (id INT); CREATE DATABASE migrations_status_migrations; CREATE TABLE migrations_status_migrations.blog_history (id INT) COMMENT = 'rak200/migrations, format 1'", ExitCode::Pending];

        yield 'MariaDB, with tables in another database, where a schema is one' => [Engine::MariaDB, 'CREATE DATABASE migrations_status_migrations; CREATE TABLE migrations_status_migrations.plans (id INT)', ExitCode::Pending, "->targets('12.3', '18', Rak200\\SqlBuilder\\Dialect\\MariaDb\\SchemaNames::Database)"];

        yield 'PostgreSQL' => [Engine::PostgreSQL, 'CREATE TABLE plans (id INT)', ExitCode::Failed];

        yield 'PostgreSQL, in another schema, with a table in parts' => [Engine::PostgreSQL, 'CREATE SCHEMA shop; CREATE TABLE shop.plans (id INT) PARTITION BY HASH (id)', ExitCode::Failed];

        yield 'PostgreSQL, with a table of an extension' => [Engine::PostgreSQL, 'CREATE TABLE spatial_ref_sys (srid INT); ALTER EXTENSION plpgsql ADD TABLE spatial_ref_sys', ExitCode::Pending];

        yield 'PostgreSQL, with the history of another project' => [Engine::PostgreSQL, "CREATE TABLE plans (id INT); CREATE SCHEMA blog; CREATE TABLE blog.history (id INT); COMMENT ON TABLE blog.history IS 'rak200/migrations, format 1'", ExitCode::Pending];
    }

    #[DataProvider('engines')]
    public function testWhatTheDriverSaysIsShownWhenAsked(Engine $engine): void
    {
        $this->make($engine);

        [$code, $out, $err] = $this->type('--check', user: 'nobody_at_all');
        [$again, , $all] = $this->type('--check -v', user: 'nobody_at_all');

        $this->assertSame([ExitCode::Failed, '', ExitCode::Failed], [$code, $out, $again]);
        $this->assertStringNotContainsString('nobody_at_all', $err);
        $this->assertStringContainsString("  bin/migrations status --config={$this->folder->path}/migrations.php --check -v\n", $err);
        $this->assertStringContainsString('nobody_at_all', $all);
    }

    /** Makes the database, and gives a connection to it. */
    private function make(Engine $engine): PDO
    {
        $this->engine = $engine;
        $this->administrator($engine)->exec('CREATE DATABASE ' . self::DATABASE);

        return $this->administrator($engine, self::DATABASE);
    }

    /** Writes a migration of the project, whose statements are the same on both servers. */
    private function file(string $name, string ...$statements): MigrationFile
    {
        $list = "'" . implode("', '", $statements) . "'";

        return $this->folder->migration("yield new RawSql([{$list}], [{$list}]);", "migrations/202601010000{$name}.php");
    }

    /**
     * Applies a migration as a runner does outside a transaction, up to its end or to its first error.
     *
     * @param bool $isCut whether it ends before its first statement, with nothing to say so
     */
    private function apply(MigrationFile $file, bool $isCut = false): void
    {
        self::assertNotNull($this->engine);
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($this->administrator($this->engine, self::DATABASE), 'test'), $policy);
        $history = new History($database, $policy);
        $recorded = RecordedMigration::fromPlan(new PlannedMigration($file, $database->target));
        $history->create();
        $id = $history->start($file, Direction::Up, 1, $recorded);
        $done = 0;

        if ($isCut) {
            return;
        }

        try {
            foreach ($recorded->statements() as $statement) {
                $database->execute($statement);
                $history->advance($id, ++$done);
            }

            $history->finish($id, $done, 5);
        } catch (PDOException $error) {
            $history->finish($id, $done, 5, $error, $done > 0);
        }
    }

    /** Starts a runner that applies a migration, in a process of its own. */
    private function start(MigrationFile $file): void
    {
        self::assertNotNull($this->engine);
        $user = $this->engine === Engine::MariaDB ? 'root' : (string) getenv('TEST_DATABASE_USER');
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/runner.php', $this->dsn($this->engine, self::DATABASE), $user, 'none', $file->path], [['pipe', 'r'], ['pipe', 'w']], $pipes);

        $this->assertIsResource($process);
        $this->assertTrue(is_resource($pipes[0]) && is_resource($pipes[1]));
        $this->runner = [$process, $pipes[0]];
        $this->assertSame("It has the lock.\n", fgets($pipes[1]));
    }

    /**
     * How `status` ended, and what went to each output, with letters for the server and the times.
     *
     * @param string      $typed the options, with a space between them
     * @param null|string $user  who connects, or null for one with every right
     * @param string      $calls what else the policy has
     *
     * @return array{ExitCode, string, string}
     */
    private function type(string $typed = '', ?string $user = null, string $calls = ''): array
    {
        self::assertNotNull($this->engine);
        $user ??= $this->engine === Engine::MariaDB ? 'root' : (string) getenv('TEST_DATABASE_USER');
        $out = '';
        $err = '';
        $path = $this->folder->write('migrations.php', <<<PHP
            <?php

            use Rak200\\Migrations\\Connection;
            use Rak200\\Migrations\\Policy;
            use Rak200\\Migrations\\Rule;

            return Policy::create()
                ->targets('12.3', '18'){$calls}
                ->folders('migrations')
                ->turnOff(Rule::RightDatabase)
                ->connect('default', static fn () => new Connection(new PDO('{$this->dsn($this->engine, self::DATABASE)}', '{$user}', (string) getenv('TEST_DATABASE_PASSWORD')), 'test'));
            PHP);

        $code = new Console(
            static function (string $text) use (&$out): void {
                $out .= $text;
            },
            static function (string $text) use (&$err): void {
                $err .= $text;
            }
        )->run(['bin/migrations', 'status', "--config={$path}", ...($typed === '' ? [] : explode(' ', $typed))]);

        return [$code, (string) preg_replace(['~^[^/\n]+/~', '~\d{4}-\d\d-\d\d \d\d:\d\d UTC~'], ['SERVER/', 'YYYY-MM-DD HH:MM UTC'], $out), $err];
    }

    /** @return array{ExitCode, string, string} how `status` ended, its first line, and the one of the last migration */
    private function last(string $typed): array
    {
        [$code, $out] = $this->type($typed);
        [$first, $table] = explode("\n\n", $out);
        $lines = explode("\n", $table);

        return [$code, "{$first}\n\n", $lines[count($lines) - 1]];
    }

    /** @return array{list<mixed>, list<mixed>} the tables of the database, and how many rows the history has, by state */
    private function state(): array
    {
        self::assertNotNull($this->engine);
        $administrator = $this->administrator($this->engine, self::DATABASE);
        $tables = self::values($administrator, "SELECT table_name FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND " . match ($this->engine) {
            Engine::MariaDB => 'table_schema = DATABASE()',
            Engine::PostgreSQL => "table_schema NOT IN ('pg_catalog', 'information_schema')",
        } . ' ORDER BY 1');

        return [$tables, $tables === [] ? [] : self::values($administrator, "SELECT CONCAT(id, ' ', state) FROM " . match ($this->engine) {
            Engine::MariaDB => 'migrations_history',
            Engine::PostgreSQL => 'migrations.history',
        } . ' ORDER BY id')];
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
