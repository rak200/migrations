<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\Migration;
use Rak200\Migrations\NonTransactionalMigration;
use Rak200\Migrations\Tests\Fixtures\RunningCommand;

use function array_map;
use function array_slice;
use function is_string;
use function preg_match_all;
use function rename;
use function str_contains;
use function strtolower;
use function unlink;
use function var_export;

/**
 * What `migrate` leaves on a database, however it ends: in a transaction and outside one, when a statement
 * fails, when its process dies, when its connection is lost, and when the history cannot be written.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers keep and undo; which statements they are asked is the unit suite's
#[Group('database')]
final class MigrateTest extends CommandTestCase
{
    private const string BLOCKED = 'Until someone settles it with resolve, no migration runs.';

    #[DataProvider('engines')]
    public function testWhatIsPendingIsAppliedOnce(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT PRIMARY KEY, price INT)');
        $this->build('01_rows', "yield Insert::create()->into('plans')->columns('id', 'price')->values(1, 10); yield Update::create()->table('plans')->set('price', 11);", down: "yield Ddl\\Table::truncate('plans');");
        $header = "SERVER/migrations_app, test\n\n";
        $where = $engine === Engine::MariaDB ? 'outside' : 'in';
        $quote = $engine === Engine::MariaDB ? '`' : '"';

        $this->assertSame([ExitCode::Done, <<<SQL
            -- {$header}-- PROJECT/migrations/20260101000000_plans.php, {$where} a transaction
            -- Nothing undoes it. It has no down(), and step 1 gives none: Raw SQL does not say what undoes it.
            CREATE TABLE plans (id INT PRIMARY KEY, price INT);

            -- PROJECT/migrations/20260101000001_rows.php, in a transaction
            INSERT INTO {$quote}plans{$quote} ({$quote}id{$quote}, {$quote}price{$quote}) VALUES (1, 10);
            UPDATE {$quote}plans{$quote} SET {$quote}price{$quote} = 11;

            -- Pending: 2. Nothing ran.

            SQL, ''], $this->type('migrate --dry-run'));
        $this->assertSame([], $this->tables());

        $this->assertSame([ExitCode::Done, "{$header}20260101000000_plans\n  Applied in N s.\n20260101000001_rows\n  Applied in N s.\n\nApplied: 2.\n", ''], $this->type('migrate'));
        $this->assertSame(['1 done 1/1', '1 done 2/2'], $this->rows());
        $this->assertSame(['1: 11'], $this->plans());
        $before = $this->snapshot();

        $this->assertSame([ExitCode::Done, "{$header}Nothing is pending.\n", ''], $this->type('migrate'));
        $this->assertSame([ExitCode::Done, "-- {$header}-- Nothing is pending.\n", ''], $this->type('migrate --dry-run'));
        $this->assertSame($before, $this->snapshot());

        $this->file('02_name', 'ALTER TABLE plans ADD COLUMN name VARCHAR(20)');

        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame(['1 done 1/1', '1 done 2/2', '2 done 1/1'], $this->rows());
        $this->assertSame(ExitCode::Done, $this->type('status --check')[0]);
    }

    #[DataProvider('engines')]
    public function testWithNoMigrationItWritesNothing(Engine $engine): void
    {
        $this->make($engine);

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nNothing is pending.\n", ''], $this->type('migrate'));
        $this->assertSame([], $this->tables());
    }

    #[DataProvider('engines')]
    public function testAPersonAtATerminalIsAskedFirst(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT PRIMARY KEY, price INT)');
        $where = $engine === Engine::MariaDB ? 'outside' : 'in';
        $question = <<<TEXT
            SERVER/migrations_app, test

              20260101000000_plans, {$where} a transaction. Statements: 1. Nothing undoes it.

            Pending: 1. With --dry-run, it prints their SQL and runs nothing.

            Apply them to SERVER/migrations_app, test? Type yes:
            TEXT;

        // What is typed is there too, as the terminal shows it.
        $this->assertSame([1, "{$question} no\n\nNobody said yes, so nothing ran.\n"], $this->answer('migrate', 'no'));
        $this->assertSame([], $this->tables());

        $this->assertSame([0, "{$question} yes\n\n20260101000000_plans\n  Applied in N s.\n\nApplied: 1.\n"], $this->answer('migrate', 'yes'));
        $this->assertSame(['1 done 1/1'], $this->rows());
    }

    /** What others do while a person reads the question. */
    #[DataProvider('engines')]
    public function testWhatWasShownIsReadAgainUnderTheLock(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT PRIMARY KEY, price INT)');

        [$code, $out] = $this->type('migrate', read: function (): string {
            $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);

            return 'yes';
        });

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nNothing is pending.\n"], [$code, $out]);
        $this->assertSame(['1 done 1/1'], $this->rows());

        $this->file('01_rows', 'INSERT INTO plans VALUES (1, 10)');

        [$code, $out, $err] = $this->type('migrate', read: function (): string {
            $this->file('01_rows', 'INSERT INTO plans VALUES (1, 100)');

            return 'yes';
        });

        $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n"], [$code, $out]);
        $this->assertStringContainsString('What is pending is not what was shown any more, so nothing ran.', $err);
        $this->assertSame([['1 done 1/1'], []], [$this->rows(), $this->plans()]);
        $this->assertSame(ExitCode::Pending, $this->type('status --check')[0], 'The lock is free.');
    }

    /** The second of its three statements waits for a row, and the test looks at what is there. */
    #[DataProvider('ways')]
    public function testWhatIsThereWhileItRuns(Engine $engine, bool $inTransaction): void
    {
        [$runner, $holder] = $this->halfway($engine, $inTransaction);

        $this->assertSame($inTransaction ? [[], []] : [['2 running 1/3'], [1]], [$this->rows(), $this->notes()]);

        $holder->commit();

        $this->assertSame([0, "  Applied in N s.\n\nApplied: 1.\n", ''], $this->end($runner));
        $this->assertSame([['2 done 3/3'], [1, 2], ['1: 11', '2: 20']], [$this->rows(), $this->notes(), $this->plans()]);
    }

    /** @return iterable<string, array{Engine, bool}> */
    public static function ways(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield "in a transaction, on {$engine->name}" => [$engine, true];

            yield "outside one, on {$engine->name}" => [$engine, false];
        }
    }

    #[DataProvider('ways')]
    public function testWhenItsProcessDies(Engine $engine, bool $inTransaction): void
    {
        [$runner, $holder] = $this->halfway($engine, $inTransaction);

        $runner->kill();
        // The server goes on with the statement, until it can end.
        $this->assertTrue(self::soon(static fn (): bool => !$runner->isRunning()));
        $holder->commit();
        $this->assertTrue(self::soon(fn (): bool => $this->type('status --check')[0] !== ExitCode::Busy));

        if (!$inTransaction) {
            [$code, , $err] = $this->type('down', calls: self::DEVELOPMENT);
            $this->assertSame(ExitCode::Failed, $code);
            $this->assertStringStartsWith("Nothing was undone:\n\n20260101000001_change stopped halfway: it began at YYYY-MM-DD HH:MM UTC, and nothing says that it ended. ", $err);
        }

        $this->assertUnknown($inTransaction);
    }

    #[DataProvider('ways')]
    public function testWhenItsConnectionIsLost(Engine $engine, bool $inTransaction): void
    {
        [$runner, $holder, $administrator] = $this->halfway($engine, $inTransaction);

        $administrator->exec(match ($engine) {
            Engine::MariaDB => 'KILL CONNECTION ' . self::number($administrator, "SELECT id FROM information_schema.processlist WHERE info LIKE 'UPDATE%'"),
            Engine::PostgreSQL => 'SELECT pg_terminate_backend(' . self::number($administrator, 'SELECT pid FROM pg_locks WHERE NOT granted') . ')',
        });

        [$code, $said, $err] = $this->end($runner);
        $this->assertSame([1, ''], [$code, $said]);
        $this->assertStringStartsWith('PROJECT/migrations/20260101000001_change.php, step ' . ($inTransaction ? 2 : 1) . ': It failed or was cut short, and that could not be written to the history. '
            . ($inTransaction ? 'Either all of the migration is there, or nothing.' : self::BLOCKED) . "\n\n  UPDATE ", $err);
        $this->assertStringEndsWith(($inTransaction ? "\n\nThis says what the history has of it:\n\n  bin/migrations status" : "\n\nThis shows what ran of it, and how to settle it:\n\n  bin/migrations resolve") . " --config=PROJECT/migrations.php\n", $err);
        $holder->commit();

        $this->assertUnknown($inTransaction);
    }

    /**
     * @param list<string>|string     $steps     the statements of the migration, or the body of its `up()`
     * @param class-string<Migration> $interface
     * @param string                  $said      what it says of the failure, after the file
     * @param string                  $row       what the history has of it
     * @param string                  $question  what is there of it, in SQL
     * @param int|string              $left      the answer
     */
    #[DataProvider('failures')]
    public function testWhenAStatementFails(Engine $engine, array|string $steps, string $interface, string $said, string $row, string $question, int|string $left): void
    {
        $this->prepare($engine);
        $this->change($steps, $interface);
        $isBlocked = str_contains($row, 'stopped');

        [$code, , $err] = $this->type('migrate', calls: '->turnOff(Rule::NoDrop)');

        $this->assertSame([ExitCode::Failed, [$row]], [$code, $this->rows()]);
        $this->assertStringStartsWith("PROJECT/migrations/20260101000001_change.php{$said}" . ($isBlocked ? ' ' . self::BLOCKED : ''), $err);
        $this->assertSame([$left], self::values($this->administrator($engine, self::DATABASE), $question));
        $this->assertSame($isBlocked ? ExitCode::Failed : ExitCode::Pending, $this->type('status --check')[0]);

        // Corrected, it runs, unless something can be left of it.
        $this->file('01_change', 'CREATE TABLE corrected (id INT)');
        [$code, $out, $err] = $this->type('migrate');

        if ($isBlocked) {
            $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n"], [$code, $out]);
            $this->assertStringStartsWith("No migration runs:\n\n20260101000001_change stopped halfway: it failed", $err);
            $this->assertNotContains('corrected', $this->tables());
        } else {
            $this->assertSame([ExitCode::Done, '', [$row, '3 done 1/1']], [$code, $err, $this->rows()]);
        }
    }

    /** @return iterable<string, array{Engine, list<string>|string, class-string<Migration>, string, string, string, int|string}> */
    public static function failures(): iterable
    {
        $undone = 'It failed, and nothing of the migration is left.';
        $halfway = static fn (int $ran, int $of): string => "It failed, and a part of the migration is there, or can be. Before this statement, {$ran} of {$of} ran.";
        $twice = "yield Insert::create()->into('notes')->columns('id')->values(1); yield Insert::create()->into('plans')->columns('id', 'price')->values(1, 0);";
        $notes = 'SELECT COUNT(*) FROM notes';

        foreach (Engine::cases() as $engine) {
            yield "in a transaction, on {$engine->name}" => [$engine, $twice, Migration::class, ", step 2: {$undone}", '2 failed 0/2', $notes, 0];

            yield "the first statement outside one, on {$engine->name}" => [$engine, ['ALTER TABLE plans ADD COLUMN price INT', 'CREATE TABLE later (id INT)'], NonTransactionalMigration::class, ", step 1: {$undone}", '2 failed 0/2', $notes, 0];

            yield "a later statement outside one, on {$engine->name}" => [$engine, ['INSERT INTO notes VALUES (1)', 'ALTER TABLE plans ADD COLUMN price INT', 'CREATE TABLE later (id INT)'], NonTransactionalMigration::class, ', step 1: ' . $halfway(1, 3), '2 stopped 1/3', $notes, 1];
        }

        foreach (['Aria', 'MyISAM', 'MEMORY'] as $storage) {
            $table = strtolower($storage) . '_logs';

            yield "two rows in {$storage}, of which the second is there already" => [Engine::MariaDB, "yield Insert::create()->into('{$table}')->columns('id')->values(2)->values(1);", Migration::class, ', step 1: ' . $halfway(0, 1), '2 stopped 0/1', "SELECT COUNT(*) FROM {$table}", 2];
        }

        yield 'a trigger that writes to Aria' => [Engine::MariaDB, "yield Insert::create()->into('logged')->columns('id')->values(2)->values(1);", Migration::class, ', step 1: ' . $halfway(0, 1), '2 stopped 0/1', "SELECT CONCAT((SELECT COUNT(*) FROM logged), ' ', (SELECT COUNT(*) FROM aria_logs))", '1 3'];

        yield 'a procedure that fails after its first rows' => [Engine::MariaDB, ['CALL fails_late()'], Migration::class, ', step 1: ' . $halfway(0, 1), '2 stopped 0/1', $notes, 1];

        yield 'a procedure that leaves a transaction open' => [Engine::MariaDB, ['CALL leaves_open()'], Migration::class, ', step 1: ' . $halfway(0, 1), '2 stopped 0/1', $notes, 0];

        yield 'a table that is made again, and dropped first' => [Engine::MariaDB, ['CREATE OR REPLACE TABLE notes (id INT PRIMARY KEY) SELECT 1 AS id UNION ALL SELECT 1'], Migration::class, ', step 1: ' . $halfway(0, 1), '2 stopped 0/1', "SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'notes' AND table_schema = DATABASE()", 0];

        yield 'a constraint that is looked at in the end' => [Engine::PostgreSQL, ['INSERT INTO notes VALUES (1)', 'INSERT INTO later_checked VALUES (9)'], Migration::class, ": {$undone}", '2 failed 0/2', $notes, 0];

        yield 'a block that commits, and then fails' => [Engine::PostgreSQL, ['DO $$ BEGIN INSERT INTO notes VALUES (1); COMMIT; INSERT INTO plans VALUES (1, 0); END $$'], NonTransactionalMigration::class, ', step 1: ' . $halfway(0, 1), '2 stopped 0/1', $notes, 1];

        yield 'an index that is made while others write' => [Engine::PostgreSQL, ['CREATE UNIQUE INDEX CONCURRENTLY plans_half ON plans ((id / 4))'], NonTransactionalMigration::class, ', step 1: ' . $halfway(0, 1), '2 stopped 0/1', "SELECT indisvalid::text FROM pg_index WHERE indexrelid = 'plans_half'::regclass", 'false'];
    }

    /** A trigger on the history refuses what it is told, for as long as the test says. */
    #[DataProvider('ways')]
    public function testWhenTheHistoryCannotBeWritten(Engine $engine, bool $inTransaction): void
    {
        $this->prepare($engine);
        $refuse = match ($engine) {
            Engine::MariaDB => ["CREATE TRIGGER refuse BEFORE UPDATE ON migrations_history FOR EACH ROW IF NEW.statements_done > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Refused.'; END IF"],
            Engine::PostgreSQL => [
                "CREATE FUNCTION refuse() RETURNS TRIGGER LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Refused.'; END $$",
                'CREATE TRIGGER refuse BEFORE UPDATE ON migrations.history FOR EACH ROW WHEN (NEW.statements_done > 0) EXECUTE FUNCTION refuse()',
            ],
        };

        foreach ($refuse as $sql) {
            $this->connect($engine, self::DATABASE, self::USER)->exec($sql);
        }

        $this->change(...self::steps($inTransaction));

        [$code, , $err] = $this->type('migrate');

        $this->assertSame([ExitCode::Failed, [$inTransaction ? '2 failed 0/3' : '2 running 0/3']], [$code, $this->rows()]);
        $this->assertStringStartsWith('PROJECT/migrations/20260101000001_change.php' . ($inTransaction
            ? ": It failed, and nothing of the migration is left.\n\n"
            : ', step 1: It ran, and that could not be written to the history. ' . self::BLOCKED . "\n\n  INSERT "), $err);
        $this->assertStringContainsString('Refused.', $err);
        $this->assertSame([$inTransaction ? [] : [1], ['1: 10', '2: 20']], [$this->notes(), $this->plans()]);
        $this->assertSame($inTransaction ? ExitCode::Pending : ExitCode::Failed, $this->type('status --check')[0]);
    }

    #[DataProvider('engines')]
    public function testARunThatFindsAnotherOneIsRefused(Engine $engine): void
    {
        [$runner, $holder] = $this->halfway($engine, false);

        [$code, $out, $err] = $this->type('migrate');
        [$dry, $sql, $why] = $this->type('migrate --dry-run');

        $this->assertSame([ExitCode::Busy, "SERVER/migrations_app, test\n\n", ExitCode::Busy, ''], [$code, $out, $dry, $sql]);
        $this->assertMatchesRegularExpression('~^Another run is going on in SERVER/migrations_app, so nothing ran\. It is of migrations_user( from \S+)?, in session \d+\.\n\nThis says when the run ends:\n\n  bin/migrations watch --config=PROJECT/migrations\.php\n$~D', $err);
        $this->assertSame($err, $why);

        // For code that has nothing left to run, the other one is not in the way.
        unlink("{$this->folder->path}/migrations/20260101000001_change.php");
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nNothing is pending.\n", ''], $this->type('migrate'));

        $holder->commit();
        $this->assertSame(0, $this->end($runner)[0]);
    }

    #[DataProvider('engines')]
    public function testItGivesUpALockAndTriesAgain(Engine $engine): void
    {
        $this->prepare($engine);
        $this->file('01_change', 'ALTER TABLE plans ADD COLUMN name VARCHAR(20)');
        $report = $this->connect($engine, self::DATABASE, self::USER);
        $report->beginTransaction();
        self::values($report, 'SELECT id FROM plans');
        $pauses = [];

        [$code, $out, $err] = $this->type('migrate --lock-timeout=1s', pause: static function (int $time) use (&$pauses, $report): void {
            $pauses[] = $time;
            $report->commit();
        });

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000001_change\n  Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n  Applied in N s.\n\nApplied: 1.\n", ''], [$code, $out, $err]);
        $this->assertSame([[1_000_000], ['2 done 1/1']], [$pauses, $this->rows()]);
    }

    #[DataProvider('engines')]
    public function testALateMigrationRunsWhenItIsNamed(Engine $engine): void
    {
        $this->prepare($engine);
        $this->file('03_newest', 'CREATE TABLE newest (id INT)');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->file('01_late', 'CREATE TABLE late (id INT)');
        $this->file('02_later', 'CREATE TABLE later (id INT)');
        $before = $this->snapshot();

        foreach (['migrate', 'migrate --dry-run', 'migrate --allow-out-of-order=20260101000001'] as $typed) {
            [$code, , $err] = $this->type($typed);

            $this->assertSame(ExitCode::Failed, $code);
            $this->assertStringContainsString("\n\nPROJECT/migrations/20260101000002_later.php is late: 20260101000003_newest ran already, and has a later version. ", $err);
            $this->assertSame(!str_contains($typed, '='), str_contains($err, 'late.php is late'));
        }

        $this->assertSame($before, $this->snapshot());

        [$code, $out] = $this->type('migrate --allow-out-of-order=20260101000001,20260101000002');

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000001_late\n  Applied in N s.\n20260101000002_later\n  Applied in N s.\n\nApplied: 2.\n"], [$code, $out]);
        $this->assertSame(
            ['["RightDatabase off"]', '["RightDatabase off"]', '["RightDatabase off","--allow-out-of-order=20260101000001","--allow-out-of-order=20260101000002"]', '["RightDatabase off","--allow-out-of-order=20260101000001","--allow-out-of-order=20260101000002"]'],
            self::values($this->administrator($engine, self::DATABASE), "SELECT flags FROM {$this->history()} ORDER BY id")
        );
        $this->assertSame(ExitCode::Done, $this->type('status --check')[0]);
    }

    /** What stops a run stops it before anything is written, and before anything else runs. */
    #[DataProvider('refusals')]
    public function testWhatIsRefusedChangesNothing(Engine $engine, string $why): void
    {
        $this->prepare($engine);
        $calls = '';

        match ($why) {
            'edited' => $this->file('00_tables', 'CREATE TABLE plans (id BIGINT)'),
            'renamed' => rename("{$this->folder->path}/migrations/20260101000000_tables.php", "{$this->folder->path}/migrations/20260101000001_tables.php"),
            'drops' => $this->file('02_drop', 'DROP TABLE plans'),
            'commits' => $this->file('02_commit', 'COMMIT'),
            'no history' => $this->administrator($engine, self::DATABASE)->exec("DROP TABLE {$this->history()}"),
            default => $calls = "->history('other')",
        };
        $this->file('05_new', 'CREATE TABLE new (id INT)');
        $before = $this->tables();

        [$code, $out, $err] = $this->type('migrate', calls: $calls);
        [$dry, $sql, $same] = $this->type('migrate --dry-run', calls: $calls);

        $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n", ExitCode::Failed, '', $before], [$code, $out, $dry, $sql, $this->tables()]);
        $this->assertStringContainsString(match ($why) {
            'edited' => 'PROJECT/migrations/20260101000000_tables.php gives other SQL than what ran. It was edited since.',
            'renamed' => 'PROJECT/migrations/20260101000001_tables.php gives the SQL of 20260101000000_tables, which ran',
            'drops' => 'PROJECT/migrations/20260101000002_drop.php, step 1: ',
            'commits' => 'It opens or ends a transaction',
            'no history' => 'The database has tables, and no history of what made them',
            default => 'says that 20260101000000_tables ran, with the same SQL.',
        }, $err);
        $this->assertStringStartsWith("No migration runs:\n\n", $err);
        $this->assertStringEndsWith("\n\nWhen it is corrected, type this again:\n\n  bin/migrations migrate --config=PROJECT/migrations.php\n", $err);
        $this->assertSame($err, str_replace('migrate --dry-run ', 'migrate ', $same));
    }

    /** @return iterable<string, array{Engine, string}> */
    public static function refusals(): iterable
    {
        foreach (Engine::cases() as $engine) {
            foreach (['edited', 'renamed', 'drops', 'commits', 'no history', 'another history'] as $why) {
                yield "{$why}, on {$engine->name}" => [$engine, $why];
            }
        }
    }

    #[DataProvider('engines')]
    public function testAUserWithNoRightToMakeTheHistoryIsToldSo(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT)');

        [$code, , $err] = $this->type('migrate', self::OTHER);

        $this->assertSame([ExitCode::Failed, []], [$code, $this->tables()]);
        $this->assertMatchesRegularExpression('~^The history \S+ cannot be made, and without it nothing runs\. The server says: SQLSTATE\[(42000|42501)\]~', $err);
    }

    #[DataProvider('engines')]
    public function testWhatAMigrationSetsIsNotThereForTheNext(Engine $engine): void
    {
        $this->prepare($engine);
        $this->file('01_sets', ...match ($engine) {
            Engine::MariaDB => ["SET foreign_key_checks = 0, sql_mode = ''", 'USE information_schema'],
            Engine::PostgreSQL => ['SET search_path = pg_catalog', 'SET lock_timeout = 0'],
        });
        $this->file('02_next', ...match ($engine) {
            Engine::MariaDB => ['CREATE TABLE seen AS SELECT DATABASE() AS place, @@foreign_key_checks AS checks, @@sql_mode AS mode'],
            Engine::PostgreSQL => ["CREATE TABLE seen AS SELECT current_schema() AS place, 1 AS checks, current_setting('lock_timeout') AS mode"],
        });

        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame([match ($engine) {
            Engine::MariaDB => 'migrations_app 1 STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION',
            Engine::PostgreSQL => 'public 1 2s',
        }], self::values($this->administrator($engine, self::DATABASE), "SELECT CONCAT(place, ' ', checks, ' ', mode) FROM seen"));
    }

    /** What the dry run says of each, and what the run then does. */
    public function testMariaDbRunsInATransactionOnlyWhatItCanUndo(): void
    {
        $this->prepare(Engine::MariaDB);
        $insert = static fn (string $table, int $id = 5): string => "yield Insert::create()->into('{$table}')->columns('id')->values({$id});";
        $this->build('01_notes', $insert('notes'));
        $this->build('02_nothing', 'return [];');
        $this->build('03_table', "yield Table::create('made')->column(Rak200\\SqlBuilder\\Ddl\\Column::create('id', Rak200\\SqlBuilder\\Ddl\\Enum\\DataType::Int));");
        $this->build('04_aria', $insert('aria_logs'));
        $this->build('05_view', $insert('seen_logs', 6));
        $this->build('06_trigger', $insert('logged'));
        $this->build('07_through', $insert('logged_through'));
        $this->build('08_asked', $insert('notes'), NonTransactionalMigration::class);
        $this->file('09_raw', 'INSERT INTO notes VALUES (6)');
        $this->file('10_makes', 'CREATE TABLE new_logs (id INT) ENGINE = Aria');
        $this->build('11_made', $insert('new_logs'));

        [$code, $sql, $err] = $this->type('migrate --dry-run');
        $this->assertSame('', $err);
        preg_match_all('~/20260101000(\d+_\w+)\.php, (in|outside) a transaction~', $sql, $matches);

        $this->assertSame([ExitCode::Done, ['001_notes in', '002_nothing in', '003_table outside', '004_aria outside', '005_view outside', '006_trigger outside', '007_through outside', '008_asked outside', '009_raw outside', '010_makes outside', '011_made in']], [
            $code,
            array_map(static fn (string $name, string $how): string => "{$name} {$how}", $matches[1], $matches[2]),
        ]);
        $this->assertSame([ExitCode::Done, ''], [$this->type('migrate')[0], $this->type('migrate')[2]]);
    }

    /** The plan of the second one is made before there is such a table. */
    public function testATableWithNoTransactionsCanBeOfTheSameRun(): void
    {
        $administrator = $this->prepare(Engine::MariaDB);
        $this->file(
            '01_makes',
            'CREATE TABLE new_logs (id INT) ENGINE = Aria',
            "CREATE TRIGGER waits BEFORE INSERT ON new_logs FOR EACH ROW BEGIN IF NEW.id = 2 THEN DO GET_LOCK('the test', 9); END IF; END"
        );
        $this->build('02_rows', "yield Insert::create()->into('new_logs')->columns('id')->values(1); yield Insert::create()->into('new_logs')->columns('id')->values(2);");
        self::values($administrator, "SELECT GET_LOCK('the test', 0)");

        $runner = $this->startMigrate();

        // In a transaction, nobody would see its row yet.
        $this->assertTrue(self::soon(fn (): bool => $this->rows() === ['2 done 2/2', '2 running 1/2']));
        self::values($administrator, "SELECT RELEASE_LOCK('the test')");
        $this->assertSame(0, $this->end($runner)[0]);
    }

    /** A user with fewer rights is shown that there is a view or a trigger, and not what it does. */
    public function testWhatTheServerDoesNotShowIsTakenForOneWithNoTransactions(): void
    {
        $this->prepare(Engine::MariaDB)->exec('GRANT INSERT, UPDATE ON ' . self::DATABASE . '.* TO ' . self::OTHER);

        foreach (['notes' => 'in', 'seen_logs' => 'outside', 'logged' => 'outside'] as $table => $how) {
            $this->build('01_change', "yield Insert::create()->into('{$table}')->columns('id')->values(5);");

            $this->assertStringContainsString("/20260101000001_change.php, {$how} a transaction\n", $this->type('migrate --dry-run', self::OTHER)[1], $table);
        }
    }

    /** Nothing tells before it runs that its trigger writes to a table that this user has no right to. */
    public function testRowsInATableThatIsNotShownAreToldWhenTheMigrationFails(): void
    {
        $administrator = $this->prepare(Engine::MariaDB);
        $administrator->exec('REVOKE SELECT ON ' . self::DATABASE . '.* FROM ' . self::OTHER);
        $administrator->exec('GRANT SELECT, INSERT ON logged TO ' . self::OTHER);
        $administrator->exec('GRANT SELECT, INSERT, UPDATE ON migrations_history TO ' . self::OTHER);
        $this->build('01_change', "yield Insert::create()->into('logged')->columns('id')->values(2)->values(1);");

        $this->assertStringContainsString("/20260101000001_change.php, in a transaction\n", $this->type('migrate --dry-run', self::OTHER)[1]);
        [$code, , $err] = $this->type('migrate', self::OTHER);

        $this->assertSame([ExitCode::Failed, ['2 stopped 0/1']], [$code, $this->rows()]);
        $this->assertStringStartsWith('PROJECT/migrations/20260101000001_change.php, step 1: It failed, and rows that it wrote to a table with no transactions stay. ' . self::BLOCKED, $err);
        $this->assertSame(['1 3'], self::values($this->administrator(Engine::MariaDB, self::DATABASE), "SELECT CONCAT((SELECT COUNT(*) FROM logged), ' ', (SELECT COUNT(*) FROM aria_logs))"));
        $this->assertSame(ExitCode::Failed, $this->type('status --check', self::OTHER)[0]);
        $this->assertSame([ExitCode::Failed, <<<'SQL'
            -- SERVER/migrations_app, test

            -- 20260101000001_change stopped halfway: it failed with the error 1062.

            -- This was rolled back, but for rows in a table with no transactions:
            INSERT INTO `logged` (`id`) VALUES (2), (1);


            SQL], array_slice($this->type('resolve', self::OTHER), 0, 2));
    }

    /** Makes the database, with what the migrations of the tests need, made by a first one. */
    private function prepare(Engine $engine): PDO
    {
        $administrator = $this->make($engine);
        $this->file('00_tables', 'CREATE TABLE plans (id INT PRIMARY KEY, price INT)', 'CREATE TABLE notes (id INT)', 'INSERT INTO plans VALUES (1, 10), (2, 20)', ...match ($engine) {
            Engine::MariaDB => [
                'CREATE TABLE aria_logs (id INT PRIMARY KEY) ENGINE = Aria',
                'CREATE TABLE myisam_logs (id INT PRIMARY KEY) ENGINE = MyISAM',
                'CREATE TABLE memory_logs (id INT PRIMARY KEY) ENGINE = MEMORY',
                'INSERT INTO aria_logs VALUES (1)',
                'INSERT INTO myisam_logs VALUES (1)',
                'INSERT INTO memory_logs VALUES (1)',
                'CREATE VIEW seen_logs AS SELECT * FROM aria_logs',
                'CREATE TABLE logged (id INT PRIMARY KEY)',
                'INSERT INTO logged VALUES (1)',
                'CREATE TRIGGER log_it BEFORE INSERT ON logged FOR EACH ROW INSERT INTO aria_logs VALUES (NEW.id + 100)',
                'CREATE TABLE logged_through (id INT PRIMARY KEY)',
                'CREATE PROCEDURE log_through(id INT) INSERT INTO aria_logs VALUES (id + 200)',
                'CREATE TRIGGER log_it_through BEFORE INSERT ON logged_through FOR EACH ROW CALL log_through(NEW.id)',
                'CREATE PROCEDURE fails_late() BEGIN SELECT 1; INSERT INTO notes VALUES (1); INSERT INTO plans VALUES (1, 0); END',
                'CREATE PROCEDURE leaves_open() BEGIN START TRANSACTION; INSERT INTO notes VALUES (1); END',
            ],
            Engine::PostgreSQL => ['CREATE TABLE later_checked (plan INT REFERENCES plans (id) DEFERRABLE INITIALLY DEFERRED)'],
        });
        $this->assertSame([ExitCode::Done, ''], [$this->type('migrate')[0], $this->type('migrate')[2]]);

        return $administrator;
    }

    /**
     * Writes the migration that a test is about.
     *
     * @param list<string>|string     $steps     its statements, or the body of its `up()`
     * @param class-string<Migration> $interface
     */
    private function change(array|string $steps, string $interface): void
    {
        $list = var_export($steps, true);
        $this->build('01_change', is_string($steps) ? $steps : "yield new RawSql({$list}, {$list});", $interface);
    }

    /**
     * Three statements that run in a transaction on both servers, or outside one on both.
     *
     * @return array{list<string>|string, class-string<Migration>}
     */
    private static function steps(bool $inTransaction): array
    {
        return $inTransaction
            ? ["yield Insert::create()->into('notes')->columns('id')->values(1); yield Update::create()->table('plans')->set('price', 11)->where(Expr::eq('id', 1)); yield Insert::create()->into('notes')->columns('id')->values(2);", Migration::class]
            : [['INSERT INTO notes VALUES (1)', 'UPDATE plans SET price = 11 WHERE id = 1', 'INSERT INTO notes VALUES (2)'], NonTransactionalMigration::class];
    }

    /**
     * Starts a run whose second statement waits for a row that a session of the test has.
     *
     * @return array{RunningCommand, PDO, PDO} the run, that session, and one with every right
     */
    private function halfway(Engine $engine, bool $inTransaction): array
    {
        $administrator = $this->prepare($engine);
        $this->change(...self::steps($inTransaction));
        $holder = $this->connect($engine, self::DATABASE, self::USER);
        $holder->beginTransaction();
        self::values($holder, 'SELECT id FROM plans WHERE id = 1 FOR UPDATE');
        $runner = $this->startMigrate();
        $this->assertTrue(self::soon(static fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE info LIKE 'UPDATE%' AND time_ms > 100",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1]));

        return [$runner, $holder, $administrator];
    }

    /** What is left when nothing says how the run ended, and what the next one does. */
    private function assertUnknown(bool $inTransaction): void
    {
        $this->assertSame($inTransaction ? [[], []] : [['2 running 1/3'], [1]], [$this->rows(), $this->notes()]);
        $plans = $this->plans();

        [$code, , $err] = $this->type('migrate');

        if ($inTransaction) {
            $this->assertSame(['1: 10', '2: 20'], $plans);
            $this->assertSame([ExitCode::Done, ['2 done 3/3'], [1, 2], ['1: 11', '2: 20']], [$code, $this->rows(), $this->notes(), $this->plans()]);
        } else {
            $this->assertSame([ExitCode::Failed, ['2 running 1/3'], [1], $plans], [$code, $this->rows(), $this->notes(), $this->plans()]);
            $this->assertStringStartsWith("No migration runs:\n\n20260101000001_change stopped halfway: it began at YYYY-MM-DD HH:MM UTC, and nothing says that it ended. It ran 1 of 3 statements, and the next one can have run too. " . self::BLOCKED, $err);
        }
    }

    /** @return list<mixed> each attempt after what {@see self::prepare()} ran: its run, its state, and how many statements ran */
    private function rows(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT CONCAT(batch, ' ', state, ' ', statements_done, '/', statements_total) FROM {$this->history()} WHERE name <> 'tables' ORDER BY id");
    }

    /** @return list<mixed> */
    private function notes(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), 'SELECT id FROM notes ORDER BY id');
    }

    /** @return list<mixed> */
    private function plans(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT CONCAT(id, ': ', price) FROM plans ORDER BY id");
    }

    /** @return array{list<mixed>, list<mixed>} the tables, and every attempt with its times */
    private function snapshot(): array
    {
        return [$this->tables(), self::values($this->administrator($this->engine(), self::DATABASE), "SELECT CONCAT(id, ' ', state, ' ', started_at, ' ', finished_at) FROM {$this->history()} ORDER BY id")];
    }

    /** The one number that a query gives. */
    private static function number(PDO $pdo, string $sql): int
    {
        $number = self::values($pdo, $sql)[0] ?? null;
        self::assertIsInt($number);

        return $number;
    }
}
