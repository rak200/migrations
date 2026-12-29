<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Connection;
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

use function count;
use function explode;
use function unlink;

/**
 * What `status` says of a database, by what the server has.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers answer; what is made of the answers is the unit suite's
#[Group('database')]
final class StatusTest extends CommandTestCase
{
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

        [$ended, $out] = $this->type('status');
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
        $this->assertSame([ExitCode::Done, ExitCode::Failed], [$ended, $this->type('status --check')[0]]);
    }

    #[DataProvider('engines')]
    public function testItWritesNothingAndNeedsOnlyToRead(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $files = [$this->file('00_a', 'CREATE TABLE a (id INT)'), $this->file('01_b', 'CREATE TABLE b (id INT)')];

        $this->assertSame(ExitCode::Pending, $this->type('status --check', self::OTHER)[0]);
        $this->assertSame([[], []], $this->state());

        $this->apply($files[0]);
        $engine === Engine::MariaDB || $administrator->exec('GRANT USAGE ON SCHEMA migrations TO ' . self::OTHER . '; GRANT SELECT ON migrations.history TO ' . self::OTHER);
        $before = $this->state();

        $this->assertSame(ExitCode::Pending, $this->type('status --check', self::OTHER)[0]);
        $this->assertSame($before, $this->state());

        $this->apply($files[1]);

        $this->assertSame(ExitCode::Done, $this->type('status --check', self::OTHER)[0]);
    }

    /** The runner dies while its statement waits on the server, which goes on with it. */
    #[DataProvider('engines')]
    public function testARunThatDiesIsToldFromOneThatGoesOn(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $this->apply($this->file('00_plans', 'CREATE TABLE plans (id INT)'));
        $this->file('01_name', 'ALTER TABLE plans ADD COLUMN name VARCHAR(20)');
        $report = $this->connect($engine, self::DATABASE, self::USER);
        $report->beginTransaction();
        $report->query('SELECT id FROM plans');
        $busy = [ExitCode::Busy, "SERVER/migrations_app, test. A run is going on, so this can change at any moment.\n\n", match ($engine) {
            Engine::MariaDB => 'running  YYYY-MM-DD HH:MM UTC  20260101000001_name',
            // Its row is in the transaction of the migration, and nobody else sees it.
            Engine::PostgreSQL => 'pending                        20260101000001_name',
        }];

        $runner = $this->startMigrate();
        $waits = fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE state = 'Waiting for table metadata lock'",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1];
        $this->assertTrue(self::soon($waits));
        $this->assertSame($busy, $this->last('--check'));

        $runner->kill();
        $this->assertTrue(self::soon(static fn (): bool => !$runner->isRunning()));
        $this->assertSame($busy, $this->last('--check'), 'The server is still at it.');

        $report->commit();
        $this->assertTrue(self::soon(fn (): bool => $this->type('status --check')[0] !== ExitCode::Busy));
        $this->assertSame([match ($engine) {
            Engine::MariaDB => ExitCode::Failed,
            Engine::PostgreSQL => ExitCode::Pending,
        }, "SERVER/migrations_app, test\n\n", match ($engine) {
            Engine::MariaDB => 'stopped  YYYY-MM-DD HH:MM UTC  20260101000001_name',
            Engine::PostgreSQL => 'pending                        20260101000001_name',
        }], $this->last('--check'));

        // On MariaDB the statement did run, with nobody left to say so.
        $columns = self::values($report, "SELECT column_name FROM information_schema.columns WHERE table_name = 'plans' AND table_schema IN ('public', 'migrations_app') ORDER BY ordinal_position");
        $this->assertSame($engine === Engine::MariaDB ? ['id', 'name'] : ['id'], $columns);
    }

    /** @param string $sql what makes tables with no migration */
    #[DataProvider('olderTables')]
    public function testTablesWithNoHistoryStopWhatIsPending(Engine $engine, string $sql, ExitCode $code, string $calls = ''): void
    {
        $this->make($engine);
        $database = $this->administrator($engine, self::DATABASE);
        $database->exec($sql);

        $this->assertSame(ExitCode::Done, $this->type('status --check', null, $calls)[0], 'Nothing is pending.');

        $this->file('00_a', 'CREATE TABLE a (id INT)');

        $this->assertSame($code, $this->type('status --check', null, $calls)[0]);
    }

    /** @return iterable<string, array{0: Engine, 1: string, 2: ExitCode, 3?: string}> */
    public static function olderTables(): iterable
    {
        yield 'MariaDB' => [Engine::MariaDB, 'CREATE TABLE plans (id INT)', ExitCode::Failed];

        yield 'MariaDB, with a table that keeps its old rows' => [Engine::MariaDB, 'CREATE TABLE plans (id INT) WITH SYSTEM VERSIONING', ExitCode::Failed];

        yield 'MariaDB, with a view' => [Engine::MariaDB, 'CREATE VIEW plans AS SELECT 1 AS id', ExitCode::Pending];

        yield 'MariaDB, with the history of another project' => [Engine::MariaDB, "CREATE TABLE plans (id INT); CREATE TABLE blog_history (id INT) COMMENT = 'rak200/migrations, format 1'", ExitCode::Pending];

        yield 'MariaDB, with that history in a database of its own' => [Engine::MariaDB, "CREATE TABLE plans (id INT); CREATE DATABASE migrations_app_migrations; CREATE TABLE migrations_app_migrations.blog_history (id INT) COMMENT = 'rak200/migrations, format 1'", ExitCode::Pending];

        yield 'MariaDB, with tables in another database, where a schema is one' => [Engine::MariaDB, 'CREATE DATABASE migrations_app_migrations; CREATE TABLE migrations_app_migrations.plans (id INT)', ExitCode::Pending, "->targets('12.3', '18', Rak200\\SqlBuilder\\Dialect\\MariaDb\\SchemaNames::Database)"];

        yield 'PostgreSQL' => [Engine::PostgreSQL, 'CREATE TABLE plans (id INT)', ExitCode::Failed];

        yield 'PostgreSQL, in another schema, with a table in parts' => [Engine::PostgreSQL, 'CREATE SCHEMA shop; CREATE TABLE shop.plans (id INT) PARTITION BY HASH (id)', ExitCode::Failed];

        yield 'PostgreSQL, with a table of an extension' => [Engine::PostgreSQL, 'CREATE TABLE spatial_ref_sys (srid INT); ALTER EXTENSION plpgsql ADD TABLE spatial_ref_sys', ExitCode::Pending];

        yield 'PostgreSQL, with the history of another project' => [Engine::PostgreSQL, "CREATE TABLE plans (id INT); CREATE SCHEMA blog; CREATE TABLE blog.history (id INT); COMMENT ON TABLE blog.history IS 'rak200/migrations, format 1'", ExitCode::Pending];
    }

    /** The same project for more than one client, each with a schema and a history of its own. */
    public function testTheSameMigrationsInAnotherSchemaAreNoDoubt(): void
    {
        $administrator = $this->make(Engine::PostgreSQL);
        $administrator->exec('CREATE SCHEMA AUTHORIZATION ' . self::USER . '; CREATE SCHEMA second AUTHORIZATION ' . self::USER);
        $this->file('00_plans', 'CREATE TABLE plans (id INT)');
        $first = '->searchPath("migrations_user")->history("first_history")';
        $second = '->searchPath("second")->history("second_history")';

        $this->assertSame(ExitCode::Done, $this->type('migrate', calls: $first)[0]);
        $this->assertSame([ExitCode::Done, ExitCode::Pending], [$this->type('status --check', calls: $first)[0], $this->type('status --check', calls: $second)[0]]);
        $this->assertSame(ExitCode::Done, $this->type('migrate', calls: $second)[0]);

        // The first again, after its policy gave the history another place.
        [$code, $out] = $this->type('status --check', calls: '->searchPath("migrations_user")->history("other")');

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertMatchesRegularExpression('~\nerror: The history "other"\."history" has nothing, and "(first|second)_history"\."history", in the same database, says that 20260101000000_plans ran, with the same SQL\. ~', $out);
    }

    #[DataProvider('engines')]
    public function testWhatTheDriverSaysIsShownWhenAsked(Engine $engine): void
    {
        $this->make($engine);

        [$code, $out, $err] = $this->type('status --check', 'nobody_at_all');
        [$again, , $all] = $this->type('status --check -v', 'nobody_at_all');

        $this->assertSame([ExitCode::Failed, '', ExitCode::Failed], [$code, $out, $again]);
        $this->assertStringNotContainsString('nobody_at_all', $err);
        $this->assertStringContainsString("  bin/migrations status --check --config=PROJECT/migrations.php -v\n", $err);
        $this->assertStringContainsString('nobody_at_all', $all);
    }

    /**
     * Applies a migration as a runner does outside a transaction, up to its end or to its first error.
     *
     * @param bool $isCut whether it ends before its first statement, with nothing to say so
     */
    private function apply(MigrationFile $file, bool $isCut = false): void
    {
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($this->connect($this->engine(), self::DATABASE, self::USER), 'test'), $policy);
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

    /** @return array{ExitCode, string, string} how `status` ended, its first line, and the one of the last migration */
    private function last(string $typed): array
    {
        [$code, $out] = $this->type("status {$typed}");
        [$first, $table] = explode("\n\n", $out);
        $lines = explode("\n", $table);

        return [$code, "{$first}\n\n", $lines[count($lines) - 1]];
    }

    /** @return array{list<mixed>, list<mixed>} the tables of the database, and how many rows the history has, by state */
    private function state(): array
    {
        $administrator = $this->administrator($this->engine(), self::DATABASE);
        $tables = self::values($administrator, "SELECT table_name FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND " . match ($this->engine()) {
            Engine::MariaDB => 'table_schema = DATABASE()',
            Engine::PostgreSQL => "table_schema NOT IN ('pg_catalog', 'information_schema')",
        } . ' ORDER BY 1');

        return [$tables, $tables === [] ? [] : self::values($administrator, "SELECT CONCAT(id, ' ', state) FROM {$this->history()} ORDER BY id")];
    }
}
