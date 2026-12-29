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

use function count;

/**
 * What `baseline` records of a database that is older than its migrations, and what the next run does there.
 *
 * @internal
 */
#[CoversNothing] // it proves what the next run does on the servers; what is recorded is the unit suite's
#[Group('database')]
final class BaselineTest extends CommandTestCase
{
    /** What the command says of the database first, and then what is recorded. */
    private const string LISTS = <<<'TEXT'
        SERVER/migrations_app, test

        The database has these, and no run applies them:

          20260101000000_plans
          20260101000001_notes

        The database does not have these, and the next run applies them:

          20260101000002_price


        TEXT;

    #[DataProvider('engines')]
    public function testWhatAnOlderDatabaseHasDoesNotRun(Engine $engine): void
    {
        $person = $this->older($engine);

        [$code, , $err] = $this->type('migrate');
        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString("\nThe database has tables, and no history of what made them, so nothing says which of these migrations it has already. baseline records that: --to= takes the version of the last one that it has, or none.\n", $err);

        $this->assertSame([ExitCode::Done, self::LISTS . "Recorded: the database has 2 of 3 migrations. None of their SQL ran.\n", ''], $this->say('20260101000001'));

        $this->assertSame([ExitCode::Pending, <<<'TEXT'
            SERVER/migrations_app, test

            applied  YYYY-MM-DD HH:MM UTC  20260101000000_plans (recorded by baseline)
            applied  YYYY-MM-DD HH:MM UTC  20260101000001_notes (recorded by baseline)
            pending                        20260101000002_price

            Migrations: 3. Pending: 1. Warnings: 0. Errors: 0.

            TEXT, ''], $this->type('status --check'));
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame(['plans 1 up done 0/1', 'notes 1 up done 0/1', 'price 2 up done 1/1'], $this->attempts());
        $this->assertSame(['1: 5'], self::values($person, "SELECT CONCAT(id, ': ', price) FROM plans"), 'Its rows are there.');
        $this->assertSame(ExitCode::Done, $this->type('status --check')[0]);
    }

    /** For tables that no migration makes. The migrations only change them. */
    #[DataProvider('engines')]
    public function testADatabaseThatHasNoneOfThemRunsEachOne(Engine $engine): void
    {
        $person = $this->older($engine);
        $this->folder->remove();
        $this->setUp();
        $this->file('02_price', 'ALTER TABLE plans ADD COLUMN price INT DEFAULT 5');
        $this->assertSame(ExitCode::Failed, $this->type('status --check')[0]);

        $this->assertSame([ExitCode::Done, <<<'TEXT'
            SERVER/migrations_app, test

            The database does not have these, and the next run applies them:

              20260101000002_price

            Recorded: the database has 0 of 1 migrations. None of their SQL ran.

            TEXT, ''], $this->say('none'));

        [$code, $out] = $this->type('status --check');
        $this->assertSame(ExitCode::Pending, $code);
        $this->assertStringContainsString("\npending  YYYY-MM-DD HH:MM UTC  20260101000002_price (recorded by baseline)\n", $out);
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nThe history says that already, so there is nothing to record.\n", ''], $this->say('none'));
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame([['price 1 down done 0/1', 'price 2 up done 1/1'], ['1: 5']], [$this->attempts(), self::values($person, "SELECT CONCAT(id, ': ', price) FROM plans")]);
    }

    /** Then a run would find it edited, as after any other. */
    #[DataProvider('engines')]
    public function testWhatIsRecordedIsWhatTheFileGives(Engine $engine): void
    {
        $this->older($engine);
        $this->assertSame(ExitCode::Done, $this->say('20260101000001')[0]);
        $this->file('01_notes', 'CREATE TABLE notes (id BIGINT)');

        [$code, $out] = $this->type('status --check');

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString('PROJECT/migrations/20260101000001_notes.php gives other SQL than what ran. It was edited since.', $out);
    }

    #[DataProvider('engines')]
    public function testOnlyAHistoryThatSaysNothingTakesABaseline(Engine $engine): void
    {
        $this->older($engine);
        $this->assertSame(ExitCode::Done, $this->say('20260101000000')[0]);
        $before = $this->attempts();

        foreach (['20260101000001', 'none'] as $to) {
            [$code, $out, $err] = $this->say($to);
            $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n"], [$code, $out]);
            $this->assertStringStartsWith('The history says already that the database has 20260101000000_plans, and baseline is only for one that says nothing. ', $err);
        }

        $this->assertSame(ExitCode::Done, $this->say('20260101000000')[0], 'It says the same.');
        $this->assertSame($before, $this->attempts());

        $this->assertSame(ExitCode::Done, $this->type('resolve --applied=20260101000001', calls: "->development('test')")[0]);
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame(['plans 1 up done 0/1', 'notes 2 up done 0/1', 'price 3 up done 1/1'], $this->attempts());
    }

    /** A first run stopped there, and then a person loaded a copy that has the tables. */
    #[DataProvider('engines')]
    public function testWhatStoppedHalfwayIsSettledFirst(Engine $engine): void
    {
        $this->make($engine);
        $twice = "['CREATE TABLE plans (id INT)', 'CREATE TABLE plans (id INT)']";
        $this->build('00_plans', "yield new RawSql({$twice}, {$twice});", NonTransactionalMigration::class);
        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);
        $this->assertSame(['plans 1 up stopped 1/2'], $this->attempts());

        [$code, , $err] = $this->say('20260101000000');
        $this->assertSame([ExitCode::Failed, ['plans 1 up stopped 1/2']], [$code, $this->attempts()]);
        $this->assertStringStartsWith("20260101000000_plans stopped halfway, so resolve has to settle it first.\n", $err);

        $this->assertSame(ExitCode::Done, $this->type('resolve --rolled-back=20260101000000', calls: "->development('test')")[0]);
        $this->assertSame(ExitCode::Done, $this->say('20260101000000')[0]);
        $this->assertSame(['plans 1 up stopped 1/2', 'plans 1 down done 0/2', 'plans 2 up done 0/2'], $this->attempts());
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nNothing is pending.\n", ''], $this->type('migrate'));
    }

    #[DataProvider('engines')]
    public function testADatabaseWithNoTableIsNotOlder(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT)');

        [$code, , $err] = $this->say('20260101000000');

        $this->assertSame([ExitCode::Failed, []], [$code, $this->tables()]);
        $this->assertStringStartsWith("The migrations up to 20260101000000 make a table, and the database SERVER/migrations_app has none. So it does not have all of them.\n", $err);
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->say('none')[0], $this->type('migrate')[0]]);
        $this->assertSame(['plans 1 down done 0/1', 'plans 2 up done 1/1'], $this->attempts());
    }

    /** As where each client has a history, and the same migrations. */
    #[DataProvider('engines')]
    public function testAnotherHistoryWithTheSameMigrationsIsLeftAlone(Engine $engine): void
    {
        $person = $this->make($engine);
        $this->file('00_notes', 'CREATE TABLE IF NOT EXISTS notes (id INT)', 'INSERT INTO notes VALUES (1)');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $other = "->history('other')";

        [$code, , $err] = $this->type('migrate', calls: $other);
        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString(' If it was not, baseline records which ones ran here: --to= takes the version of the last one, or none.', $err);

        $this->assertSame(ExitCode::Done, $this->say('none', $other)[0]);
        $this->assertSame(ExitCode::Done, $this->type('migrate', calls: $other)[0]);
        $this->assertSame([[1, 1], ['notes 1 up done 2/2']], [self::values($person, 'SELECT id FROM notes'), $this->attempts()]);
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('status --check')[0], $this->type('status --check', calls: $other)[0]]);
    }

    #[DataProvider('engines')]
    public function testInProductionAPersonAtATerminalSaysIt(Engine $engine): void
    {
        $this->older($engine);
        $typed = 'baseline --to=20260101000001';
        $question = self::LISTS . 'Record that SERVER/migrations_app, test, has 2 of 3 migrations? Type yes:';
        $before = $this->tables();

        $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n", "The policy file does not say that test is for development, so a person has to say this at a terminal, and there is none here. Nothing was recorded.\n"], $this->type($typed));
        // What is typed is there too, as the terminal shows it.
        $this->assertSame([1, "{$question} no\n\nNobody said yes, so nothing was recorded.\n"], $this->answer($typed, 'no'));
        $this->assertSame($before, $this->tables(), 'There is no history yet.');

        $this->assertSame([0, "{$question} yes\n\nRecorded: the database has 2 of 3 migrations. None of their SQL ran.\n"], $this->answer($typed, 'yes'));
        $this->assertSame(['plans 1 up done 0/1', 'notes 1 up done 0/1'], $this->attempts());
    }

    /** What another person does while one reads the question. */
    #[DataProvider('engines')]
    public function testWhatWasShownIsReadAgainUnderTheLock(Engine $engine): void
    {
        $this->older($engine);
        $meanwhile = fn (callable $do): array => $this->type('baseline --to=20260101000001', read: static function () use ($do): string {
            $do();

            return 'yes';
        });

        [$code, $out, $err] = $meanwhile(fn () => $this->file('01_notes', 'CREATE TABLE notes (id BIGINT)'));
        $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n"], [$code, $out]);
        $this->assertStringContainsString('What was shown is not so any more, so nothing was recorded.', $err);

        $this->assertSame(ExitCode::Done, $meanwhile(fn () => $this->assertSame(ExitCode::Done, $this->say('20260101000001')[0]))[0]);
        $this->assertSame(['plans 1 up done 0/1', 'notes 1 up done 0/1'], $this->attempts(), 'Once, though two people said so.');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0], 'The lock is free.');
    }

    #[DataProvider('engines')]
    public function testNothingIsRecordedWhileARunIsGoingOn(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_slow', $engine === Engine::MariaDB ? 'SELECT SLEEP(60)' : 'SELECT pg_sleep(60)');
        $runner = $this->startMigrate();

        [$code, , $err] = $this->say('none');

        $this->assertSame(ExitCode::Busy, $code);
        $this->assertStringStartsWith('Another run is going on in SERVER/migrations_app, so nothing was recorded. It is of migrations_user', $err);
        $this->assertTrue($runner->isRunning());
    }

    /** A trigger on the history refuses the second one, and with only the first there, the other would run. */
    #[DataProvider('engines')]
    public function testThereIsNoPartOfABaseline(Engine $engine): void
    {
        $person = $this->older($engine);
        $this->assertSame(ExitCode::Done, $this->say('none')[0]);
        $before = $this->attempts();
        $refuse = match ($engine) {
            Engine::MariaDB => ["CREATE TRIGGER refuse BEFORE INSERT ON migrations_history FOR EACH ROW IF NEW.name = 'notes' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Refused.'; END IF"],
            Engine::PostgreSQL => [
                "CREATE FUNCTION refuse() RETURNS TRIGGER LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Refused.'; END $$",
                "CREATE TRIGGER refuse BEFORE INSERT ON migrations.history FOR EACH ROW WHEN (NEW.name = 'notes') EXECUTE FUNCTION refuse()",
            ],
        };

        foreach ($refuse as $sql) {
            $person->exec($sql);
        }

        [$code, , $err] = $this->say('20260101000001');

        $this->assertSame([ExitCode::Failed, $before], [$code, $this->attempts()]);
        $this->assertStringContainsString('Refused.', $err);
        $this->assertSame([ExitCode::Done, [...$before, 'plans 2 up done 0/1']], [$this->say('20260101000000')[0], $this->attempts()]);
    }

    /** The history was made then, and it has nothing in it. That says nothing, and not that the database has none. */
    #[DataProvider('engines')]
    public function testWhatCannotBeWrittenLeavesTheDoubt(Engine $engine): void
    {
        $this->older($engine);
        $administrator = $this->administrator($engine, self::DATABASE);
        $administrator->exec(match ($engine) {
            Engine::MariaDB => 'REVOKE INSERT ON ' . self::DATABASE . '.* FROM ' . self::USER,
            Engine::PostgreSQL => 'ALTER DEFAULT PRIVILEGES FOR ROLE ' . self::USER . ' REVOKE INSERT ON TABLES FROM ' . self::USER,
        });

        [$code, , $err] = $this->say('20260101000001');
        $this->assertSame([ExitCode::Failed, [], 3], [$code, $this->attempts(), count($this->tables())]);
        $this->assertMatchesRegularExpression('~INSERT command denied|permission denied for table history~', $err);

        [$code, , $err] = $this->type('migrate');
        $this->assertSame([ExitCode::Failed, []], [$code, $this->attempts()]);
        $this->assertStringContainsString('The database has tables, and no history of what made them', $err);

        $administrator->exec('GRANT INSERT ON ' . ($engine === Engine::MariaDB ? self::DATABASE . '.*' : 'migrations.history') . ' TO ' . self::USER);
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->say('20260101000001')[0], $this->type('migrate')[0]]);
        $this->assertSame(['plans 1 up done 0/1', 'notes 1 up done 0/1', 'price 2 up done 1/1'], $this->attempts());
    }

    /** As in a dump of the schema alone, which has the history too, and none of its rows. */
    #[DataProvider('engines')]
    public function testACopyWithNoRowsHasEachTableAndSaysNothingOfIt(Engine $engine): void
    {
        $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT)');
        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->administrator($engine, self::DATABASE)->exec("DELETE FROM {$this->history()}");
        $this->file('01_name', 'ALTER TABLE plans ADD COLUMN name INT');

        [$code, , $err] = $this->type('migrate');
        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString('The database has tables, and no history of what made them', $err);

        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->say('20260101000000')[0], $this->type('migrate')[0]]);
        $this->assertSame(['plans 1 up done 0/1', 'name 2 up done 1/1'], $this->attempts());
    }

    #[DataProvider('engines')]
    public function testAUserWithNoRightToMakeTheHistoryRecordsNothing(Engine $engine): void
    {
        $this->older($engine);
        $before = $this->tables();

        [$code, , $err] = $this->type('baseline --to=20260101000001', self::OTHER, "->development('test')");

        $this->assertSame([ExitCode::Failed, $before], [$code, $this->tables()]);
        $this->assertMatchesRegularExpression('~^The history \S+ cannot be made, and without it nothing runs\. The server says: SQLSTATE\[(42000|42501)\]~', $err);
    }

    /** A database with two tables and a row, and three migrations. Two of them make what is there. */
    private function older(Engine $engine): PDO
    {
        $this->make($engine);
        $person = $this->connect($engine, self::DATABASE, self::USER);
        $made = ['CREATE TABLE plans (id INT)', 'CREATE TABLE notes (id INT)'];

        foreach ([...$made, 'INSERT INTO plans VALUES (1)'] as $sql) {
            $person->exec($sql);
        }

        $this->file('00_plans', $made[0]);
        $this->file('01_notes', $made[1]);
        $this->file('02_price', 'ALTER TABLE plans ADD COLUMN price INT DEFAULT 5');

        return $person;
    }

    /**
     * Types `baseline`, where nobody is asked.
     *
     * @return array{ExitCode, string, string}
     */
    private function say(string $to, string $calls = ''): array
    {
        return $this->type("baseline --to={$to}", calls: "->development('test'){$calls}");
    }
}
