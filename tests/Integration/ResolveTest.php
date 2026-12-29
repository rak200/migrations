<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\NonTransactionalMigration;

use function rename;
use function unlink;
use function var_export;

/**
 * What `resolve` says of a database, and what the next run does after each thing that a person says there.
 *
 * @internal
 */
#[CoversNothing] // it proves what the next run does on the servers; what is recorded is the unit suite's
#[Group('database')]
final class ResolveTest extends CommandTestCase
{
    private const string APPLIED = '--applied=20260101000001';

    private const string ROLLED_BACK = '--rolled-back=20260101000001';

    #[DataProvider('engines')]
    public function testWhatAPersonFinishedDoesNotRunAgain(Engine $engine): void
    {
        $person = $this->halfway($engine);
        $error = $engine === Engine::MariaDB ? '1060' : '42701';

        $this->assertSame([ExitCode::Failed, <<<SQL
            -- SERVER/migrations_app, test

            -- 20260101000001_change stopped halfway: it failed with the error {$error}.

            -- This ran:
            INSERT INTO notes VALUES (1);

            -- This failed, and can have left something:
            ALTER TABLE plans ADD COLUMN price INT;

            -- This did not run:
            CREATE TABLE later (id INT);


            SQL, <<<'TEXT'
            When the database has all of it, such as after you finish it by hand:

              bin/migrations resolve --config=PROJECT/migrations.php --applied=20260101000001

            When it has nothing of it, such as after you undo it by hand:

              bin/migrations resolve --config=PROJECT/migrations.php --rolled-back=20260101000001

            TEXT], $this->type('resolve'));
        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);

        $person->exec('CREATE TABLE later (id INT)');
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nRecorded: the database has 20260101000001_change. None of its SQL ran.\n", ''], $this->say(self::APPLIED));

        $this->assertStringContainsString("applied  YYYY-MM-DD HH:MM UTC  20260101000001_change (recorded by resolve)\n", $this->type('status')[1]);
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame(['tables 1 up done 2/2', 'change 2 up stopped 1/3', 'change 2 up done 0/3', 'next 3 up done 1/1'], $this->rows());
        $this->assertSame([[1], ExitCode::Done], [self::values($person, 'SELECT id FROM notes'), $this->type('status --check')[0]]);
        $this->assertSame([ExitCode::Done, "-- SERVER/migrations_app, test\n\n-- Nothing stopped halfway.\n", ''], $this->type('resolve'));
    }

    #[DataProvider('engines')]
    public function testWhatAPersonUndidRunsAgainFromItsFirstStatement(Engine $engine): void
    {
        $person = $this->halfway($engine);
        $person->exec('DELETE FROM notes');
        $this->change('name');

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nRecorded: the database does not have 20260101000001_change. None of its SQL ran.\n", ''], $this->say(self::ROLLED_BACK));

        $this->assertStringContainsString("pending  YYYY-MM-DD HH:MM UTC  20260101000001_change (undone, recorded by resolve)\n", $this->type('status')[1]);
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame(['tables 1 up done 2/2', 'change 2 up stopped 1/3', 'change 2 down done 0/3', 'change 3 up done 3/3', 'next 3 up done 1/1'], $this->rows());
        $this->assertSame([[1], ExitCode::Done], [self::values($person, 'SELECT id FROM notes'), $this->type('status --check')[0]]);
    }

    /** With the SQL of then, the next run would find that its file was edited, and stop. */
    #[DataProvider('engines')]
    public function testWhatIsRecordedIsWhatTheFileGivesNow(Engine $engine): void
    {
        $person = $this->halfway($engine);
        $this->change('name');

        $this->assertStringEndsWith("\n-- Its file does not give this any more:\nALTER TABLE plans ADD COLUMN price INT;\n\n-- Its file gives this now:\nALTER TABLE plans ADD COLUMN name INT;\n\n", $this->type('resolve')[1]);
        $person->exec('ALTER TABLE plans ADD COLUMN name INT');
        $person->exec('CREATE TABLE later (id INT)');
        $this->assertSame(ExitCode::Done, $this->say(self::APPLIED)[0]);

        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('migrate')[0], $this->type('status --check')[0]]);
    }

    #[DataProvider('engines')]
    public function testItNeedsNoFile(Engine $engine): void
    {
        foreach ([self::APPLIED => 'missing', self::ROLLED_BACK => null] as $typed => $standing) {
            $this->halfway($engine);
            [, $shown] = $this->type('resolve');
            unlink("{$this->folder->path}/migrations/20260101000001_change.php");

            $this->assertSame([ExitCode::Failed, $shown], [($said = $this->type('resolve'))[0], $said[1]]);
            $this->assertSame(ExitCode::Done, $this->say($typed)[0]);

            $standing === null
                ? $this->assertStringNotContainsString('_change', $this->type('status')[1])
                : $this->assertStringContainsString("{$standing}  YYYY-MM-DD HH:MM UTC  20260101000001_change (recorded by resolve)\n", $this->type('status')[1]);
            $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('migrate')[0], $this->type('status --check')[0]]);
            $this->tearDown();
            $this->setUp();
        }
    }

    /** The second of its three statements waits for a row when the runner dies, and the server goes on with it. */
    #[DataProvider('engines')]
    public function testNothingIsSaidWhileTheServerIsAtIt(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $this->file('00_tables', 'CREATE TABLE plans (id INT PRIMARY KEY, price INT)', 'CREATE TABLE notes (id INT)', 'INSERT INTO plans VALUES (1, 10)');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->outside('INSERT INTO notes VALUES (1)', 'UPDATE plans SET price = 11 WHERE id = 1', 'INSERT INTO notes VALUES (2)');
        $person = $this->connect($engine, self::DATABASE, self::USER);
        $person->beginTransaction();
        self::values($person, 'SELECT id FROM plans WHERE id = 1 FOR UPDATE');
        $runner = $this->startMigrate();
        $this->assertTrue(self::soon(static fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE info LIKE 'UPDATE%' AND time_ms > 100",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1]));
        $runner->kill();
        $this->assertTrue(self::soon(static fn (): bool => !$runner->isRunning()));

        [$code, $out, $err] = $this->type('resolve');
        $this->assertSame([ExitCode::Busy, "-- SERVER/migrations_app, test. A run is going on, so this can change at any moment.\n\n-- Nothing stopped halfway.\n"], [$code, $out]);
        $this->assertSame("\nThis says when the run ends:\n\n  bin/migrations watch --config=PROJECT/migrations.php\n", $err);

        [$code, , $err] = $this->say(self::APPLIED);
        $this->assertSame(ExitCode::Busy, $code);
        $this->assertStringStartsWith('Another run is going on in SERVER/migrations_app, so nothing was recorded. It is of migrations_user', $err);

        $person->commit();
        $this->assertTrue(self::soon(fn (): bool => $this->type('resolve')[0] !== ExitCode::Busy));
        $this->assertSame([ExitCode::Failed, <<<'SQL'
            -- SERVER/migrations_app, test

            -- 20260101000001_change stopped halfway: nothing says how it ended.

            -- This ran:
            INSERT INTO notes VALUES (1);

            -- This can have run too, or a part of it:
            UPDATE plans SET price = 11 WHERE id = 1;

            -- This did not run:
            INSERT INTO notes VALUES (2);


            SQL], [($said = $this->type('resolve'))[0], $said[1]]);

        $person->exec('UPDATE plans SET price = 11 WHERE id = 1');
        $person->exec('INSERT INTO notes VALUES (2)');
        $this->assertSame(ExitCode::Done, $this->say(self::APPLIED)[0]);
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nNothing is pending.\n", ''], $this->type('migrate'));
    }

    #[DataProvider('engines')]
    public function testWhatAPersonMadeFirstIsNotMadeAgain(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT, name VARCHAR(20))');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->connect($engine, self::DATABASE, self::USER)->exec('CREATE INDEX plans_name ON plans (name)');
        $this->file('01_index', 'CREATE INDEX plans_name ON plans (name)');
        $this->file('02_next', 'CREATE TABLE next_one (id INT)');

        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);
        $this->assertSame(ExitCode::Done, $this->say(self::APPLIED)[0]);
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);

        $this->assertSame(['plans 1 up done 1/1', 'index 2 up failed 0/1', 'index 3 up done 0/1', 'next 4 up done 1/1'], $this->rows());
        $this->assertSame(ExitCode::Done, $this->type('status --check')[0]);
    }

    /** As after a table came back from an older copy. */
    #[DataProvider('engines')]
    public function testWhatTheDatabaseLostRunsAgain(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT)');
        $this->file('01_name', 'ALTER TABLE plans ADD COLUMN name INT');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $person = $this->connect($engine, self::DATABASE, self::USER);
        $person->exec('ALTER TABLE plans DROP COLUMN name');
        $this->assertSame(ExitCode::Done, $this->type('status --check')[0], 'The history knows nothing of it.');

        $this->assertSame(ExitCode::Done, $this->say(self::ROLLED_BACK)[0]);
        $this->assertSame(ExitCode::Pending, $this->type('status --check')[0]);
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);

        $this->assertSame(['plans 1 up done 1/1', 'name 1 up done 1/1', 'name 1 down done 0/1', 'name 2 up done 1/1'], $this->rows());
        $this->assertSame([], self::values($person, 'SELECT name FROM plans'), 'The column is there.');
    }

    #[DataProvider('engines')]
    public function testAFileWithAnotherVersionIsRecordedUnderIt(Engine $engine): void
    {
        $this->make($engine);
        $old = $this->file('00_plans', 'CREATE TABLE plans (id INT)');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        rename($old->path, "{$this->folder->path}/migrations/20260101000001_plans.php");

        [$code, $out] = $this->type('status --check');
        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString(' If the new one is meant, resolve takes --applied=20260101000001.', $out);

        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->say(self::APPLIED)[0], $this->say('--rolled-back=20260101000000')[0]]);
        $this->assertSame([ExitCode::Done, <<<'TEXT'
            SERVER/migrations_app, test

            applied  YYYY-MM-DD HH:MM UTC  20260101000001_plans (recorded by resolve)

            Migrations: 1. Pending: 0. Warnings: 0. Errors: 0.

            TEXT, ''], $this->type('status --check'));
    }

    #[DataProvider('engines')]
    public function testWhatTheDatabaseCannotHaveIsNotRecorded(Engine $engine): void
    {
        $this->make($engine);
        $this->file('01_plans', 'CREATE TABLE plans (id INT)');

        [$code, , $err] = $this->say(self::APPLIED);
        $this->assertSame([ExitCode::Failed, []], [$code, $this->tables()]);
        $this->assertStringStartsWith("20260101000001_plans makes a table, and the database SERVER/migrations_app has none. So it does not have all of it.\n", $err);

        $this->connect($engine, self::DATABASE, self::USER)->exec('CREATE TABLE older (id INT)');

        [$code, , $err] = $this->say(self::APPLIED);
        $this->assertSame([ExitCode::Failed, ['older']], [$code, $this->tables()]);
        $this->assertStringStartsWith('The database has tables, and no history of what made them, ', $err);
    }

    #[DataProvider('engines')]
    public function testInProductionAPersonAtATerminalSaysIt(Engine $engine): void
    {
        $this->halfway($engine);
        $before = $this->rows();
        $error = $engine === Engine::MariaDB ? '1060' : '42701';
        $question = <<<TEXT
            SERVER/migrations_app, test

            -- 20260101000001_change stopped halfway: it failed with the error {$error}.

            -- This ran:
            INSERT INTO notes VALUES (1);

            -- This failed, and can have left something:
            ALTER TABLE plans ADD COLUMN price INT;

            -- This did not run:
            CREATE TABLE later (id INT);

            After this, the next run applies all of it again, from the first statement. Record that SERVER/migrations_app, test, has nothing of it? Type yes:
            TEXT;

        [$code, , $err] = $this->type('resolve ' . self::ROLLED_BACK);
        $this->assertSame([ExitCode::Failed, "The policy file does not say that test is for development, so a person has to say this at a terminal, and there is none here. Nothing was recorded.\n"], [$code, $err]);
        // What is typed is there too, as the terminal shows it.
        $this->assertSame([1, "{$question} no\n\nNobody said yes, so nothing was recorded.\n"], $this->answer('resolve ' . self::ROLLED_BACK, 'no'));
        $this->assertSame($before, $this->rows());

        $this->assertSame([0, "{$question} yes\n\nRecorded: the database does not have 20260101000001_change. None of its SQL ran.\n"], $this->answer('resolve ' . self::ROLLED_BACK, 'yes'));
        $this->assertSame([...$before, 'change 2 down done 0/3'], $this->rows());
    }

    /** What another person says while one reads the question. */
    #[DataProvider('engines')]
    public function testWhatWasShownIsReadAgainUnderTheLock(Engine $engine): void
    {
        $this->halfway($engine);
        $meanwhile = fn (string $typed): array => $this->type('resolve ' . self::APPLIED, read: function () use ($typed): string {
            $this->assertSame(ExitCode::Done, $this->say($typed)[0]);

            return 'yes';
        });

        [$code, $out, $err] = $meanwhile(self::ROLLED_BACK);
        $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n"], [$code, $out]);
        $this->assertStringContainsString('What was shown is not so any more, so nothing was recorded.', $err);
        $this->assertSame(['change 2 up stopped 1/3', 'change 2 down done 0/3'], $this->rows('change'));

        $this->assertSame(ExitCode::Done, $meanwhile(self::APPLIED)[0]);
        $this->assertSame(['change 2 up stopped 1/3', 'change 2 down done 0/3', 'change 3 up done 0/3'], $this->rows('change'), 'Once, though two people said so.');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0], 'The lock is free.');
    }

    /** A trigger on the history refuses the end of the attempt. */
    #[DataProvider('engines')]
    public function testWhatCannotBeWrittenIsNotRecorded(Engine $engine): void
    {
        $person = $this->halfway($engine);
        $before = $this->rows();
        $refuse = match ($engine) {
            Engine::MariaDB => ["CREATE TRIGGER refuse BEFORE UPDATE ON migrations_history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Refused.'"],
            Engine::PostgreSQL => [
                "CREATE FUNCTION refuse() RETURNS TRIGGER LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Refused.'; END $$",
                'CREATE TRIGGER refuse BEFORE UPDATE ON migrations.history FOR EACH ROW EXECUTE FUNCTION refuse()',
            ],
        };

        foreach ($refuse as $sql) {
            $person->exec($sql);
        }

        [$code, $out, $err] = $this->say(self::APPLIED);

        $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n", $before], [$code, $out, $this->rows()]);
        $this->assertStringContainsString('Refused.', $err);
    }

    #[DataProvider('engines')]
    public function testToShowItNeedsOnlyToRead(Engine $engine): void
    {
        $this->halfway($engine);
        $engine === Engine::MariaDB || $this->administrator($engine, self::DATABASE)->exec('GRANT USAGE ON SCHEMA migrations TO ' . self::OTHER . '; GRANT SELECT ON migrations.history TO ' . self::OTHER);
        $before = $this->rows();

        $this->assertSame($this->type('resolve'), $this->type('resolve', self::OTHER));
        $this->assertSame(ExitCode::Failed, $this->type('resolve ' . self::APPLIED, self::OTHER, "->development('test')")[0]);
        $this->assertSame($before, $this->rows());
    }

    /** A migration that stopped at its second statement of three, with one more after it. Gives a connection for a person. */
    private function halfway(Engine $engine): PDO
    {
        $this->make($engine);
        $this->file('00_tables', 'CREATE TABLE plans (id INT PRIMARY KEY, price INT)', 'CREATE TABLE notes (id INT)');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->change('price');
        $this->file('02_next', 'CREATE TABLE next_one (id INT)');
        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);

        return $this->connect($engine, self::DATABASE, self::USER);
    }

    /** Writes that migration. The column `price` is there already. */
    private function change(string $column): void
    {
        $this->outside('INSERT INTO notes VALUES (1)', "ALTER TABLE plans ADD COLUMN {$column} INT", 'CREATE TABLE later (id INT)');
    }

    /** Writes a migration that runs outside a transaction on both servers. */
    private function outside(string ...$statements): void
    {
        $list = var_export($statements, true);
        $this->build('01_change', "yield new RawSql({$list}, {$list});", NonTransactionalMigration::class);
    }

    /**
     * Types `resolve` with an option, where nobody is asked.
     *
     * @return array{ExitCode, string, string}
     */
    private function say(string $typed): array
    {
        return $this->type("resolve {$typed}", calls: "->development('test')");
    }

    /** @return list<mixed> each attempt: the name, the run, the direction, the state, and how many statements ran */
    private function rows(string $name = '%'): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT CONCAT(name, ' ', batch, ' ', direction, ' ', state, ' ', statements_done, '/', statements_total) FROM {$this->history()} WHERE name LIKE '{$name}' ORDER BY id");
    }

    /** @return list<mixed> every table of the database, the history included */
    private function tables(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT table_name FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND " . match ($this->engine()) {
            Engine::MariaDB => 'table_schema = DATABASE()',
            Engine::PostgreSQL => "table_schema NOT IN ('pg_catalog', 'information_schema')",
        } . ' ORDER BY 1');
    }
}
