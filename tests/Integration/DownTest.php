<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\Migration;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\NonTransactionalMigration;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Reach;
use Rak200\Migrations\Reverter;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Runner;
use Rak200\Migrations\Tests\Fixtures\RunningCommand;

use function array_map;
use function array_slice;
use function count;
use function explode;
use function implode;
use function is_string;
use function rtrim;
use function substr;
use function unlink;
use function var_export;

/**
 * What `down` leaves on a database, however it ends, and what the next command does there. That what is
 * recorded undoes a migration, whatever that changes, is for the test of the reversal.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers keep and undo; which statements they are asked is the unit suite's
#[Group('database')]
final class DownTest extends CommandTestCase
{
    private const string BLOCKED = 'Until someone settles it with resolve, no migration runs.';

    /** The steps of a migration that stops at the last one, as its index is of a column that is not there. */
    private const string STOPS = "yield Table::alter('plans')->addColumn(Column::create('price', DataType::Int)); yield Table::create('later')->column(Column::create('id', DataType::Int)); yield Index::create('by_price')->table('plans')->columns(['cost']);";

    /** The same, once that is corrected. */
    private const string RIGHT = "yield Table::alter('plans')->addColumn(Column::create('price', DataType::Int)); yield Table::create('later')->column(Column::create('id', DataType::Int)); yield Index::create('by_price')->table('plans')->columns(['price']);";

    #[DataProvider('engines')]
    public function testItGoesAsFarBackAsItIsTold(Engine $engine): void
    {
        $this->make($engine);
        $history = $engine === Engine::MariaDB ? 'migrations_history' : 'history';
        $this->table('00_a');
        $this->migrate();
        $this->table('02_c');
        $this->table('03_d');
        $this->migrate();
        // Late, so it is the last one that was applied.
        $this->table('01_b');
        $this->migrate('--allow-out-of-order=20260101000001');
        $this->assertSame(['a', 'b', 'c', 'd', $history], $this->tables());

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000001_b\n  Undone in N s.\n\nUndone: 1.\n", ''], $this->down());
        $this->assertSame(['a', 'c', 'd', $history], $this->tables());

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000003_d\n  Undone in N s.\n20260101000002_c\n  Undone in N s.\n\nUndone: 2.\n", ''], $this->down('--batch'));
        $this->assertSame(['a', $history], $this->tables());

        $this->assertSame([ExitCode::Done, ExitCode::Pending], [$this->down('--batch')[0], $this->type('status --check')[0]]);
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nThere is nothing to undo.\n", ''], $this->down('--batch'));
        $this->assertSame([$history], $this->tables());

        // In the order of their versions now, and in one run.
        $this->migrate();
        $this->assertSame(ExitCode::Done, $this->down('--to=20260101000001')[0]);
        $this->assertSame(['a', 'b', $history], $this->tables());
        $this->assertSame(ExitCode::Done, $this->down('--to=none')[0]);
        $this->assertSame([$history], $this->tables());
        $this->assertSame(['a 1 up done 1/1', 'a 1 down done 1/1', 'a 4 up done 1/1', 'a 4 down done 1/1'], $this->attempts('a'));
        $this->assertSame(['b 3 up done 1/1', 'b 3 down done 1/1', 'b 4 up done 1/1', 'b 4 down done 1/1'], $this->attempts('b'));
    }

    /** What it runs was recorded, so it is of the migration as it was applied. */
    #[DataProvider('engines')]
    public function testItNeedsNoFile(Engine $engine): void
    {
        $this->make($engine);
        $gone = $this->table('00_a');
        $this->table('01_b');
        $this->table('02_c');
        $this->migrate();
        unlink($gone->path);
        $this->file('01_b', 'CREATE TABLE another (id INT)');
        $this->build('02_c', 'return 1;');

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000002_c\n  Undone in N s.\n20260101000001_b\n  Undone in N s.\n20260101000000_a\n  Undone in N s.\n\nUndone: 3.\n", ''], $this->down('--to=none'));

        $this->table('02_c');
        $this->migrate();
        $this->assertSame(['another', 'c'], array_slice($this->tables(), 0, 2));
    }

    #[DataProvider('engines')]
    public function testOneThatNothingUndoesStopsAllOfThem(Engine $engine): void
    {
        $this->make($engine);
        $this->table('00_a');
        $this->file('01_b', $create = 'CREATE TABLE b (id INT)');
        $this->table('02_c');
        $this->migrate();
        $before = [$this->tables(), $this->attempts()];
        $again = "\n\nWhen it is corrected, type this again:\n\n  bin/migrations down --to=none --config=PROJECT/migrations.php\n";

        $this->assertSame([
            ExitCode::Failed,
            "SERVER/migrations_app, test\n\n",
            "Nothing was undone:\n\nNothing undoes 20260101000001_b. Write a down() in its file, and record it with resolve --applied=20260101000001. Or undo it by hand, and record that with resolve --rolled-back=20260101000001.{$again}",
        ], $this->down('--to=none'));

        $this->build('01_b', "yield new RawSql('{$create}', '{$create}');", down: "yield Table::drop('b');");
        $this->assertSame("Nothing was undone:\n\nNothing was recorded to undo 20260101000001_b, and its file gives that now. resolve takes --applied=20260101000001, and records it.{$again}", $this->down('--to=none')[2]);
        $this->assertSame($before, [$this->tables(), $this->attempts()]);

        $this->assertSame(ExitCode::Done, $this->type('resolve --applied=20260101000001', calls: self::DEVELOPMENT)[0]);
        $this->assertSame(ExitCode::Done, $this->down('--to=none')[0]);
        $this->assertCount(1, $this->tables(), 'Only the history is there.');
    }

    /** It runs, and what it says shows what is not in it. */
    #[DataProvider('engines')]
    public function testADownThatWasCorrectedSinceIsNotTheOneThatRuns(Engine $engine): void
    {
        $this->make($engine);
        $this->table('00_a');
        $this->build('01_b', $up = "yield Update::create()->table('a')->set('id', 1);", down: "yield Update::create()->table('a')->set('id', 2);");
        $this->migrate();
        $this->build('01_b', $up, down: "yield Update::create()->table('a')->set('id', 3);");
        $person = $this->connect($engine, self::DATABASE, self::USER);
        $person->exec('INSERT INTO a VALUES (1)');

        [$code, $out] = $this->down('--dry-run');
        $this->assertSame(ExitCode::Done, $code);
        $this->assertStringContainsString(" = 2;\n", $out);

        [$code, $out] = $this->down();
        $this->assertSame([ExitCode::Done, [2]], [$code, self::values($person, 'SELECT id FROM a')]);
        $this->assertStringStartsWith("SERVER/migrations_app, test\n\nwarning: 20260101000001_b has something else in its file to undo it now, and what was recorded when it was applied is what runs. resolve takes --applied=20260101000001, and records what the file gives.\n\n20260101000001_b\n", $out);
    }

    /** What is older than its migrations was not made by them. */
    #[DataProvider('engines')]
    public function testWhatWasThereBeforeItsMigrationsStays(Engine $engine): void
    {
        $this->make($engine);
        $person = $this->connect($engine, self::DATABASE, self::USER);
        $person->exec('CREATE TABLE a (id INT PRIMARY KEY)');
        // Of no migration. With no table at all, the history is what has to go.
        $person->exec('CREATE TABLE older (id INT)');
        $this->table('00_a');
        $this->assertSame(ExitCode::Done, $this->type('baseline --to=20260101000000', calls: self::DEVELOPMENT)[0]);
        $this->table('01_b');
        $this->migrate();

        $this->assertSame(ExitCode::Done, $this->down()[0]);
        [$code, , $err] = $this->down();

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringStartsWith("Nothing was undone:\n\nNothing undoes 20260101000000_a, since baseline recorded it: the database is older than it. If it has to go, undo it by hand, and record that with resolve --rolled-back=20260101000000.\n", $err);
        $this->assertSame('a', $this->tables()[0]);

        $person->exec('DROP TABLE a');
        $this->assertSame(ExitCode::Done, $this->type('resolve --rolled-back=20260101000000', calls: self::DEVELOPMENT)[0]);
        $this->assertSame("SERVER/migrations_app, test\n\nThere is nothing to undo.\n", $this->down()[1]);
        $this->migrate();
        $this->assertSame(['a', 'b'], array_slice($this->tables(), 0, 2));
    }

    /** The environment of these tests, where the policy says nothing of it. */
    #[DataProvider('engines')]
    public function testInProductionItErasesNothingAndAPersonIsAsked(Engine $engine): void
    {
        $this->make($engine);
        $this->table('00_a');
        $this->build('01_index', "yield Index::create('a_id')->table('a')->columns(['id']);");
        $this->migrate();
        $before = [$this->tables(), $this->attempts()];
        $asks = static fn (): never => throw new LogicException('It asked.');
        $drop = $engine === Engine::MariaDB ? 'DROP INDEX `a_id` ON `a`' : 'DROP INDEX "a_id"';
        $place = $engine === Engine::MariaDB ? 'outside' : 'in';
        $question = "SERVER/migrations_app, test\n\n-- 20260101000001_index: this undoes it, {$place} a transaction.\n{$drop};\n\nTo undo: 1.\n\nUndo them in SERVER/migrations_app, test? Type yes: ";

        $this->assertSame(ExitCode::Usage, $this->type('down', read: $asks)[0]);
        $this->assertSame(
            [ExitCode::Failed, "SERVER/migrations_app, test\n\n", "The policy file does not say that test is for development, so a person has to say this at a terminal, and there is none here. Nothing was undone.\n"],
            $this->type('down --to=20260101000000')
        );
        [$code, , $err] = $this->type('down --to=none', read: $asks);
        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringStartsWith("Nothing was undone:\n\nWhat undoes 20260101000000_a can erase data. The policy file does not say that test is for development, so that takes Rule::NoDrop off there.\n", $err);
        // What is typed is there too, as the terminal shows it.
        $this->assertSame([1, "{$question}no\n\nNobody said yes, so nothing was undone.\n"], $this->answer('down --to=20260101000000', 'no'));
        $this->assertSame($before, [$this->tables(), $this->attempts()]);

        $this->assertSame([0, "{$question}yes\n\n20260101000001_index\n  Undone in N s.\n\nUndone: 1.\n"], $this->answer('down --to=20260101000000', 'yes'));
        // As when it is typed again after the connection was lost.
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nThere is nothing to undo.\n", ''], $this->type('down --to=20260101000000', read: $asks));

        $this->assertSame(ExitCode::Done, $this->type('down --to=none', calls: '->turnOff(Rule::NoDrop)', read: static fn (): string => 'yes')[0]);
        $this->assertCount(1, $this->tables(), 'Only the history is there.');
    }

    /** What another run does while a person reads the question. */
    #[DataProvider('engines')]
    public function testWhatWasShownIsReadAgainUnderTheLock(Engine $engine): void
    {
        $this->make($engine);
        $this->table('00_a');
        $this->migrate();
        $meanwhile = function (string $verb): string {
            $this->table('01_b');
            $this->assertSame(ExitCode::Done, $this->type($verb, calls: self::DEVELOPMENT)[0]);

            return 'yes';
        };

        [$code, $out, $err] = $this->type('down', calls: self::DEVELOPMENT, read: static fn (): string => $meanwhile('migrate'));
        $this->assertSame([ExitCode::Failed, "SERVER/migrations_app, test\n\n"], [$code, $out]);
        $this->assertStringContainsString('What would be undone is not what was shown any more, so nothing was undone. Another run ended meanwhile.', $err);
        $this->assertSame(['a', 'b'], array_slice($this->tables(), 0, 2));

        [$code, $out] = $this->type('down --to=none', calls: self::DEVELOPMENT, read: static fn (): string => $meanwhile('down --to=none'));
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nThere is nothing to undo.\n"], [$code, $out]);
        $this->assertSame(['b 2 up done 1/1', 'b 2 down done 1/1'], $this->attempts('b'), 'Once, though two people said so.');
    }

    #[DataProvider('engines')]
    public function testWhenOneInATransactionFailsNothingIsUndone(Engine $engine): void
    {
        $person = $this->prepare($engine, "yield Insert::create()->into('notes')->columns('id')->values(1); yield Insert::create()->into('plans')->columns('id', 'price')->values(2, 20);");
        $person->exec('INSERT INTO plans VALUES (2, 0)');
        $before = $this->snapshot();

        [$code, , $err] = $this->down();

        $this->assertSame([ExitCode::Failed, 'change 2 down failed 0/2', $before], [$code, $this->last(), $this->snapshot()]);
        $this->assertStringStartsWith('20260101000001_change, step 2 of what undoes it: It failed, and nothing was undone.', $err);
        $this->assertStringEndsWith("\n\nWhen it is corrected, type this again:\n\n  bin/migrations down --config=PROJECT/migrations.php\n\nWhat ran was recorded when the migration was applied. After you write or correct its down(), this records that one:\n\n  bin/migrations resolve --config=PROJECT/migrations.php --applied=20260101000001\n", $err);
        $this->assertStringContainsString('20260101000001_change (undoing it failed, with the error ' . ($engine === Engine::MariaDB ? '1062' : '23505') . ")\n", $this->type('status')[1]);
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('status --check')[0], $this->type('migrate')[0]], 'It is applied still.');

        // In its place among the others, it is the last one still.
        $person->exec('DELETE FROM plans WHERE id = 2');
        $this->assertSame([ExitCode::Done, 'change 2 down done 2/2'], [$this->down()[0], $this->last()]);
    }

    /** Whether it was put back by hand, or its end was done by hand. */
    #[DataProvider('ends')]
    public function testOneThatStoppedHalfwayBlocksWhatComesNextUntilItIsSettled(Engine $engine, bool $isPutBack): void
    {
        $statements = ['DELETE FROM notes', 'ALTER TABLE plans ADD COLUMN price INT', 'DROP TABLE later'];
        $person = $this->prepare($engine, $statements, NonTransactionalMigration::class);
        $error = $engine === Engine::MariaDB ? '1060' : '42701';

        [$code, , $err] = $this->down();

        $this->assertSame([ExitCode::Failed, 'change 2 down stopped 1/3', []], [$code, $this->last(), self::values($person, 'SELECT id FROM notes')]);
        $this->assertStringStartsWith('20260101000001_change, step 1 of what undoes it: It failed, and a part of the migration is there, or can be. Before this statement, 1 of 3 ran. ' . self::BLOCKED, $err);
        $this->assertStringEndsWith("\n\nThis shows what ran of it, and how to settle it:\n\n  bin/migrations resolve --config=PROJECT/migrations.php\n", $err);
        $stopped = "20260101000001_change stopped halfway, while it was undone: it failed with the error {$error}. It ran 1 of 3 statements, and the next one can have left something. " . self::BLOCKED;
        $this->assertStringStartsWith("Nothing was undone:\n\n{$stopped}\n", $this->down('--to=none')[2]);
        $this->assertStringStartsWith("No migration runs:\n\n{$stopped}\n", $this->type('migrate')[2]);

        $this->assertSame([ExitCode::Failed, <<<SQL
            -- SERVER/migrations_app, test

            -- 20260101000001_change stopped halfway, while it was undone: it failed with the error {$error}.

            -- This ran:
            DELETE FROM notes;

            -- This failed, and can have left something:
            ALTER TABLE plans ADD COLUMN price INT;

            -- This did not run:
            DROP TABLE later;


            SQL, <<<'TEXT'
            When the database has all of it, such as after you make again by hand what went:

              bin/migrations resolve --config=PROJECT/migrations.php --applied=20260101000001

            When it has nothing of it, such as after you undo the rest by hand:

              bin/migrations resolve --config=PROJECT/migrations.php --rolled-back=20260101000001

            TEXT], $this->type('resolve'));

        if ($isPutBack) {
            $person->exec('INSERT INTO notes VALUES (9)');
            // The file can say by now what undoes it as it should be.
            $this->change("yield new RawSql(['DELETE FROM notes', 'DROP TABLE later'], ['DELETE FROM notes', 'DROP TABLE later']);", NonTransactionalMigration::class);
            $this->assertSame(ExitCode::Done, $this->type('resolve --applied=20260101000001', calls: self::DEVELOPMENT)[0]);
            $this->assertSame(['change 2 up done 2/2', 'change 2 down stopped 1/3', 'change 2 up done 0/2'], $this->attempts('change'));
            $this->assertSame([ExitCode::Done, 'change 2 down done 2/2'], [$this->down()[0], $this->last()]);
        } else {
            $person->exec('DROP TABLE later');
            $this->assertSame(ExitCode::Done, $this->type('resolve --rolled-back=20260101000001', calls: self::DEVELOPMENT)[0]);
            $this->assertSame(['change 2 up done 2/2', 'change 2 down stopped 1/3', 'change 2 down done 0/3'], $this->attempts('change'));
        }

        $this->migrate();
        $this->assertSame(['change 3 up done 2/2', [9]], [$this->last(), self::values($person, 'SELECT id FROM notes')]);
    }

    /** @return iterable<string, array{Engine, bool}> */
    public static function ends(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield "put back by hand, on {$engine->name}" => [$engine, true];

            yield "undone by hand, on {$engine->name}" => [$engine, false];
        }
    }

    /** What ran of it is undone, and once the file is corrected all of it runs. */
    #[DataProvider('engines')]
    public function testInDevelopmentWhatRanOfOneThatStoppedIsUndone(Engine $engine): void
    {
        $this->plans($engine);
        $before = $this->columns();
        $this->step(self::STOPS);

        [$code, , $err] = $this->type('migrate', calls: self::DEVELOPMENT);

        $this->assertSame([ExitCode::Failed, 'change 2 up stopped 2/3', ['later.id', 'plans.id', 'plans.price']], [$code, $this->last(), $this->columns()]);
        $this->assertStringStartsWith('PROJECT/migrations/20260101000001_change.php, step 3: It failed, and a part of the migration is there. Before this statement, 2 of 3 ran. Until down undoes that part, or someone settles it with resolve, no migration runs.', $err);
        $this->assertStringEndsWith("\n\nThis undoes what is there of it:\n\n  bin/migrations down --config=PROJECT/migrations.php\n", $err);
        $this->assertStringStartsWith(
            "No migration runs:\n\n20260101000001_change stopped halfway: it failed with the error " . ($engine === Engine::MariaDB ? '1072' : '42703') . '. It ran 2 of 3 statements, and the next one left nothing. Until down undoes what is there of it, or someone settles it with resolve, no migration runs.',
            $this->type('migrate', calls: self::DEVELOPMENT)[2]
        );

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000001_change\n  Undone in N s.\n\nUndone: 1.\n", ''], $this->down());
        $this->assertSame([['change 2 up stopped 2/3', 'change 2 down done 2/2'], $before], [$this->attempts('change'), $this->columns()]);

        $this->step(self::RIGHT);
        $this->migrate();
        $this->assertSame(['change 3 up done 3/3', ExitCode::Done], [$this->last(), $this->type('status --check')[0]]);
        $this->assertSame([ExitCode::Done, 'change 3 down done 3/3', $before], [$this->down()[0], $this->last(), $this->columns()]);
    }

    /** What undoes the steps that ran is recorded when it stops, whatever the policy says of the environment then. */
    #[DataProvider('engines')]
    public function testWhatRanIsUndoneWhateverItsFileGivesByThen(Engine $engine): void
    {
        $this->plans($engine);
        $before = $this->columns();

        foreach ([self::RIGHT, 'return 1;', null] as $body) {
            $file = $this->stop();
            $body === null ? unlink($file->path) : $this->step($body);

            $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000001_change\n  Undone in N s.\n\nUndone: 1.\n", ''], $this->down());
            $this->assertSame($before, $this->columns());
        }
    }

    /**
     * @param null|string $down the body of its `down()`, or null when it has none
     * @param string      $last what the history has of it
     */
    #[DataProvider('unclear')]
    public function testOfWhatElseStoppedNothingIsUndone(Engine $engine, string $body, ?string $down, string $last): void
    {
        $person = $this->plans($engine);
        $work = 'BEGIN INSERT INTO later VALUES (1); COMMIT; INSERT INTO nowhere VALUES (1); END';
        $person->exec($engine === Engine::MariaDB ? "CREATE PROCEDURE p() {$work}" : "CREATE PROCEDURE p() LANGUAGE plpgsql AS '{$work}'");
        $this->step($body, $down);

        [$code, , $err] = $this->type('migrate', calls: self::DEVELOPMENT);

        $this->assertSame([ExitCode::Failed, $last], [$code, $this->last()]);
        $this->assertStringContainsString(': It failed, and a part of the migration is there, or can be. ', $err);
        $this->assertStringEndsWith("\n\nThis shows what ran of it, and how to settle it:\n\n  bin/migrations resolve --config=PROJECT/migrations.php\n", $err);
        $there = [$this->columns(), $this->attempts()];

        [$code, , $err] = $this->down('--to=none');

        $this->assertSame([ExitCode::Failed, $there], [$code, [$this->columns(), $this->attempts()]]);
        $this->assertStringStartsWith("Nothing was undone:\n\n20260101000001_change stopped halfway: it failed with the error ", $err);
        $this->assertStringContainsString(' statements, and the next one can have left something. ' . self::BLOCKED, $err);
        $this->assertStringNotContainsString('This undoes', $this->type('resolve', calls: self::DEVELOPMENT)[1]);
    }

    /** @return iterable<string, array{Engine, string, ?string, string}> */
    public static function unclear(): iterable
    {
        $create = "yield Table::create('later')->column(Column::create('id', DataType::Int));";
        $raw = static fn (string $list): string => "yield new RawSql({$list}, {$list});";

        foreach (Engine::cases() as $engine) {
            yield "with a down() of its own, on {$engine->name}" => [$engine, self::STOPS, "yield Table::drop('later'); yield Table::alter('plans')->dropColumn('price');", 'change 2 up stopped 2/3'];

            yield "after raw SQL, on {$engine->name}" => [$engine, "{$raw("'CREATE TABLE later (id INT)'")} yield Index::create('by_price')->table('plans')->columns(['cost']);", null, 'change 2 up stopped 1/2'];

            yield "inside a step, on {$engine->name}" => [$engine, "{$create} {$raw("['CREATE TABLE another (id INT)', 'ALTER TABLE nowhere ADD COLUMN x INT']")}", null, 'change 2 up stopped 2/3'];

            yield "at a procedure, which can commit, on {$engine->name}" => [$engine, "{$create} {$raw("'CALL p()'")}", null, 'change 2 up stopped 1/2'];
        }
    }

    /** With the statements that `resolve` shows. */
    #[DataProvider('engines')]
    public function testInProductionAPersonUndoesTheStepsThatRan(Engine $engine): void
    {
        $person = $this->plans($engine);
        $before = $this->columns();
        $this->step(self::STOPS);

        [$code, , $err] = $this->type('migrate');
        $this->assertSame([ExitCode::Failed, 'change 2 up stopped 2/3'], [$code, $this->last()]);
        $this->assertStringContainsString('It failed, and a part of the migration is there. Before this statement, 2 of 3 ran. ' . self::BLOCKED, $err);
        $this->assertStringEndsWith("\n\nThis shows what ran of it, and how to settle it:\n\n  bin/migrations resolve --config=PROJECT/migrations.php\n", $err);

        foreach (['', '->turnOff(Rule::NoDrop)'] as $calls) {
            [$code, , $err] = $this->type('down --to=none', calls: $calls, read: static fn (): never => throw new LogicException('It asked.'));
            $this->assertSame(ExitCode::Failed, $code);
            $this->assertStringStartsWith("Nothing was undone:\n\n20260101000001_change stopped halfway: it failed with the error ", $err);
            $this->assertStringContainsString(' statements, and the next one left nothing. ' . self::BLOCKED, $err);
        }

        [, $out, $err] = $this->type('resolve');
        $this->assertStringStartsWith("When the database has all of it, such as after you finish it by hand:\n", $err);

        foreach (explode(";\n", rtrim(explode("\n-- This undoes what ran, and can erase data:\n", $out)[1] ?? '', ";\n")) as $sql) {
            $person->exec($sql);
        }

        $this->assertSame($before, $this->columns());
        $this->assertSame([0, 'change 2 down done 0/0'], [$this->answer('resolve --rolled-back=20260101000001', 'yes')[0], $this->last()]);
        $this->step(self::RIGHT);
        $this->migrate();
    }

    #[DataProvider('engines')]
    public function testWhenNothingOfWhatRanIsUndoneItCanBeTypedAgain(Engine $engine): void
    {
        $person = $this->plans($engine);
        $before = $this->columns();
        $this->stop();
        $person->exec('DROP TABLE later');

        [$code, , $err] = $this->down();

        $this->assertSame([ExitCode::Failed, 'change 2 down failed 0/2'], [$code, $this->last()]);
        $this->assertStringStartsWith('20260101000001_change, step 1 of what undoes it: It failed, and nothing was undone.', $err);
        $this->assertStringEndsWith("\n\nWhen it is corrected, type this again:\n\n  bin/migrations down --config=PROJECT/migrations.php\n\nWhat ran was recorded when the migration stopped. This shows it, and how to settle the migration by hand:\n\n  bin/migrations resolve --config=PROJECT/migrations.php\n", $err);
        $error = 'with the error ' . ($engine === Engine::MariaDB ? '1051' : '42P01');
        $this->assertStringContainsString("stopped  YYYY-MM-DD HH:MM UTC  20260101000001_change (undoing it failed, {$error})\n", $this->type('status')[1]);
        $this->assertStringStartsWith("No migration runs:\n\n20260101000001_change stopped halfway, while it was undone: it failed {$error}. It ran 0 of 2 statements, and the next one left nothing. " . self::BLOCKED, $this->type('migrate')[2]);
        $this->assertSame(ExitCode::Usage, $this->down('--to=20260101000001')[0], 'It is not applied because of that.');

        $person->exec('CREATE TABLE later (id INT)');
        $this->assertSame([ExitCode::Done, 'change 2 down done 2/2', $before], [$this->down()[0], $this->last(), $this->columns()]);
    }

    #[DataProvider('engines')]
    public function testWhenAPartOfWhatRanIsUndoneAPersonSettlesTheRest(Engine $engine): void
    {
        $person = $this->plans($engine);
        $before = $this->columns();
        $this->stop();
        $person->exec('ALTER TABLE plans DROP COLUMN price');

        [$code, , $err] = $this->down();

        $this->assertSame([ExitCode::Failed, 'change 2 down stopped 1/2'], [$code, $this->last()]);
        $this->assertStringEndsWith("\n\nThis shows what ran of it, and how to settle it:\n\n  bin/migrations resolve --config=PROJECT/migrations.php\n", $err);
        $this->assertStringContainsString('It ran 1 of 2 statements, and the next one can have left something. ' . self::BLOCKED, $this->down()[2]);
        $this->assertStringContainsString("such as after you undo the rest by hand:\n", $this->type('resolve')[2]);

        $this->assertSame($before, $this->columns());
        $this->assertSame(ExitCode::Done, $this->type('resolve --rolled-back=20260101000001', calls: self::DEVELOPMENT)[0]);
        $this->step(self::RIGHT);
        $this->migrate();
    }

    #[DataProvider('engines')]
    public function testOneThatStoppedIsUndoneBeforeTheOthers(Engine $engine): void
    {
        $this->plans($engine);
        $this->table('01_b');
        $this->step(self::STOPS, name: '02_change');
        $undone = static fn (string ...$names): string => "SERVER/migrations_app, test\n\n" . implode('', array_map(static fn (string $name): string => "{$name}\n  Undone in N s.\n", $names)) . "\nUndone: " . count($names) . ".\n";

        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);
        // It is not there whole, so nothing goes back to it.
        $this->assertSame(ExitCode::Usage, $this->down('--to=20260101000002')[0]);
        $this->assertSame([$undone('20260101000002_change', '20260101000001_b'), ['plans.id']], [$this->down('--batch')[1], $this->columns()]);

        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);
        $this->assertSame([$undone('20260101000002_change'), ['b.id', 'plans.id']], [$this->down('--to=20260101000001')[1], $this->columns()]);

        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);
        $this->assertSame([$undone('20260101000002_change', '20260101000001_b', '20260101000000_plans'), []], [$this->down('--to=none')[1], $this->columns()]);
    }

    /** What undoes only the steps that ran would leave the others there. */
    #[DataProvider('engines')]
    public function testWhatAPersonFinishedIsUndoneWholeOrNotAtAll(Engine $engine): void
    {
        $person = $this->plans($engine);
        $before = $this->columns();
        $this->stop();
        $this->step(self::RIGHT);
        $person->exec('CREATE INDEX by_price ON plans (price)');
        $this->assertSame(ExitCode::Done, $this->type('resolve --applied=20260101000001', calls: self::DEVELOPMENT)[0]);
        $this->assertSame([ExitCode::Done, 'change 2 down done 3/3', $before], [$this->down()[0], $this->last(), $this->columns()]);

        $file = $this->stop();
        $person->exec('CREATE INDEX by_price ON plans (price)');
        unlink($file->path);
        $this->assertSame(ExitCode::Done, $this->type('resolve --applied=20260101000001', calls: self::DEVELOPMENT)[0]);
        $there = $this->columns();
        [$code, , $err] = $this->down();
        $this->assertSame([ExitCode::Failed, 'change 3 up done 0/3', $there], [$code, $this->last(), $this->columns()]);
        $this->assertStringStartsWith("Nothing was undone:\n\nNothing undoes 20260101000001_change. Write a down() in its file, ", $err);
    }

    /** The statement that was stopped left nothing. */
    #[DataProvider('engines')]
    public function testWhatCancelStoppedIsUndone(Engine $engine): void
    {
        $holder = $this->plans($engine);
        $before = $this->columns();
        $this->step("yield Table::create('later')->column(Column::create('id', DataType::Int)); yield Table::alter('plans')->addColumn(Column::create('price', DataType::Int));");
        $holder->beginTransaction();
        self::values($holder, 'SELECT id FROM plans');
        $run = $this->startRun('migrate --lock-timeout=none', self::DEVELOPMENT);
        $administrator = $this->administrator($engine, self::DATABASE);
        $this->assertTrue(self::soon(static fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE state = 'Waiting for table metadata lock'",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1]));

        $this->assertSame(ExitCode::Done, $this->type('cancel')[0]);

        [$code, , $err] = $this->end($run);
        $holder->commit();
        $this->assertSame([1, 'change 2 up stopped 1/2'], [$code, $this->last()]);
        $this->assertStringEndsWith("\n\nThis undoes what is there of it:\n\n  bin/migrations down --lock-timeout=none --config=PROJECT/migrations.php\n", $err);
        $this->assertSame([ExitCode::Done, $before], [$this->down()[0], $this->columns()]);
    }

    /** @param bool $inTransaction whether what undoes it runs in one */
    #[DataProvider('ways')]
    public function testWhenItsProcessDies(Engine $engine, bool $inTransaction): void
    {
        [$run, $holder] = $this->waiting($engine, $inTransaction);

        $run->kill();
        // The server goes on with the statement, until it can end.
        $this->assertTrue(self::soon(static fn (): bool => !$run->isRunning()));
        $holder->commit();
        $this->assertTrue(self::soon(fn (): bool => $this->type('status --check')[0] !== ExitCode::Busy));

        if ($inTransaction) {
            // Nothing is there of it, its row included. So it can be typed again.
            $this->assertSame(['change 2 up done 2/2', [9]], [$this->last(), self::values($holder, 'SELECT id FROM notes')]);
            $this->assertSame([ExitCode::Done, 'change 2 down done 3/3'], [$this->down()[0], $this->last()]);
        } else {
            $this->assertSame('change 2 down running 1/3', $this->last());
            [$code, , $err] = $this->down();
            $this->assertSame(ExitCode::Failed, $code);
            $this->assertStringStartsWith("Nothing was undone:\n\n20260101000001_change stopped halfway, while it was undone: it began at YYYY-MM-DD HH:MM UTC, and nothing says that it ended. It ran 1 of 3 statements, and the next one can have run too. " . self::BLOCKED, $err);
        }
    }

    /** @return iterable<string, array{Engine, bool}> */
    public static function ways(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield "in a transaction, on {$engine->name}" => [$engine, true];

            yield "outside one, on {$engine->name}" => [$engine, false];
        }
    }

    /** With one lock for both, nothing is applied while something is undone. */
    #[DataProvider('engines')]
    public function testWhileItRunsNothingElseDoes(Engine $engine): void
    {
        [$run, $holder] = $this->waiting($engine, false);
        $this->table('02_next');
        $other = 'Another run is going on in SERVER/migrations_app, so ';

        [$code, , $err] = $this->down('--to=none');
        $this->assertSame(ExitCode::Busy, $code);
        $this->assertStringStartsWith("{$other}nothing was undone. It is of migrations_user", $err);
        [$code, , $err] = $this->type('migrate');
        $this->assertSame(ExitCode::Busy, $code);
        $this->assertStringStartsWith("{$other}nothing ran. It is of migrations_user", $err);
        $this->assertStringContainsString("running  YYYY-MM-DD HH:MM UTC  20260101000001_change (undoing it)\n", $this->type('status')[1]);

        $holder->commit();

        $this->assertSame([0, "  Undone in N s.\n\nUndone: 1.\n", ''], $this->end($run));
        $this->assertSame('change 2 down done 3/3', $this->last());
        $this->migrate();
    }

    /** The one beside it says that, as beside `migrate`. */
    #[DataProvider('engines')]
    public function testWhatAStatementWaitsForIsUnderItsMigration(Engine $engine): void
    {
        $administrator = $this->make($engine);
        $this->table('00_a');
        $this->migrate();
        $holder = $this->connect($engine, self::DATABASE, self::USER);
        $holder->beginTransaction();
        self::values($holder, 'SELECT id FROM a');

        $run = $this->startRun('down --lock-timeout=none', self::DEVELOPMENT);

        $this->assertTrue(self::soon(static fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE state = 'Waiting for table metadata lock'",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1]));
        $this->assertMatchesRegularExpression('~^  DROP TABLE .a.\n    \d s: waiting for a lock\..*\n$~D', $run->line() . $run->line());

        $holder->commit();
        $this->assertSame([0, "  Undone in N s.\n\nUndone: 1.\n", ''], $this->end($run));
    }

    #[DataProvider('engines')]
    public function testItGivesUpALockAndTriesAgain(Engine $engine): void
    {
        $this->make($engine);
        $this->table('00_a');
        $this->migrate();
        $report = $this->connect($engine, self::DATABASE, self::USER);
        $report->beginTransaction();
        self::values($report, 'SELECT id FROM a');

        $this->assertSame(
            [ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000000_a\n  Another session has a lock that it needs, so it gave up. It tries again in 1 s.\n  Undone in N s.\n\nUndone: 1.\n", ''],
            $this->type('down --lock-timeout=1s', calls: self::DEVELOPMENT, pause: static fn (int $time): bool => $report->commit())
        );
    }

    /** On MariaDB, as `migrate` does. What was recorded can be of a server that had no such table. */
    public function testWhatATableWithNoTransactionsIsInRunsOutsideOne(): void
    {
        $person = $this->prepare(Engine::MariaDB, "yield Insert::create()->into('notes')->columns('id')->values(1); yield Insert::create()->into('plans')->columns('id', 'price')->values(1, 0);");
        $person->exec('ALTER TABLE notes ENGINE = Aria');
        $this->assertStringContainsString("-- 20260101000001_change: this undoes it, outside a transaction, and can erase data.\n", $this->down('--dry-run')[1]);

        $this->assertSame([ExitCode::Failed, 'change 2 down stopped 1/2', [1, 9]], [$this->down()[0], $this->last(), self::values($person, 'SELECT id FROM notes ORDER BY id')]);
    }

    /** A user who can only read what is there can see what would run. */
    public function testADryRunNeedsOnlyToRead(): void
    {
        $this->make(Engine::MariaDB);
        $this->table('00_a');
        $this->migrate();
        $before = $this->attempts();

        $this->assertSame(
            [ExitCode::Done, "-- SERVER/migrations_app, test\n\n-- 20260101000000_a: this undoes it, outside a transaction, and can erase data.\nDROP TABLE `a`;\n\n-- To undo: 1. Nothing ran.\n", ''],
            $this->type('down --dry-run', self::OTHER, self::DEVELOPMENT)
        );
        $this->assertSame(ExitCode::Failed, $this->type('down', self::OTHER, self::DEVELOPMENT)[0]);
        $this->assertSame([$before, 'a'], [$this->attempts(), $this->tables()[0]]);
    }

    /** As the suite of a project can do, for a `down()` that nobody ran yet. */
    #[DataProvider('engines')]
    public function testASuiteCanDoItThroughTheClasses(Engine $engine): void
    {
        $this->make($engine);
        $this->table('00_a');
        $this->table('01_b');
        $policy = Policy::create()->targets('12.3', '18')->folders("{$this->folder->path}/migrations")->development('test')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($this->connect($engine, self::DATABASE, self::USER), 'test'), $policy);
        [$runner, $reverter] = [new Runner($database, $policy), new Reverter($database, $policy)];

        $runner->migrate();
        $this->assertCount(2, $reverter->undo(Reach::All));
        $this->assertCount(1, $this->tables(), 'Only the history is there.');
        $this->assertCount(2, $runner->migrate()->migrations);
        $this->assertSame([[], ['a', 'b']], [$runner->plan()->migrations, array_slice($this->tables(), 0, 2)]);
    }

    /**
     * Types `down` where the environment is for development, and nobody is asked.
     *
     * @return array{ExitCode, string, string}
     */
    private function down(string $options = ''): array
    {
        return $this->type(rtrim("down {$options}"), calls: self::DEVELOPMENT);
    }

    /** Applies what is pending. */
    private function migrate(string $options = ''): void
    {
        $this->assertSame([ExitCode::Done, ''], [($typed = $this->type(rtrim("migrate {$options}")))[0], $typed[2]]);
    }

    /** Writes a migration that makes a table, which its builder can undo. The table has the name of the migration. */
    private function table(string $name): MigrationFile
    {
        return $this->build($name, "yield Table::create('" . substr($name, 3) . "')->column(Column::create('id', DataType::Int)->primaryKey());");
    }

    /**
     * Makes the database, with two tables and a row that a first migration made, and another migration that is applied.
     *
     * @param list<string>|string     $down      the statements that undo the second, or the body of its `down()`
     * @param class-string<Migration> $interface
     */
    private function prepare(Engine $engine, array|string $down, string $interface = Migration::class): PDO
    {
        $this->make($engine);
        $this->file('00_tables', 'CREATE TABLE plans (id INT PRIMARY KEY, price INT)', 'CREATE TABLE notes (id INT)', 'INSERT INTO plans VALUES (1, 10)');
        $this->migrate();
        $list = var_export($down, true);
        $this->change(is_string($down) ? $down : "yield new RawSql({$list}, {$list});", $interface);
        $this->migrate();

        return $this->connect($engine, self::DATABASE, self::USER);
    }

    /**
     * Writes the migration that a test is about.
     *
     * @param string                  $down      the body of its `down()`
     * @param class-string<Migration> $interface
     */
    private function change(string $down, string $interface): void
    {
        $this->build('01_change', "yield Table::create('later')->column(Column::create('id', DataType::Int)); yield Insert::create()->into('notes')->columns('id')->values(9);", $interface, $down);
    }

    /**
     * Starts to undo a migration, whose second statement for that waits for a row that a session of the test has.
     *
     * @return array{RunningCommand, PDO} the run, and that session
     */
    private function waiting(Engine $engine, bool $inTransaction): array
    {
        $holder = $inTransaction
            ? $this->prepare($engine, "yield Insert::create()->into('notes')->columns('id')->values(1); yield Update::create()->table('plans')->set('price', 11)->where(Expr::eq('id', 1)); yield Insert::create()->into('notes')->columns('id')->values(2);")
            : $this->prepare($engine, ['DELETE FROM notes', 'UPDATE plans SET price = 11 WHERE id = 1', 'DROP TABLE later'], NonTransactionalMigration::class);
        $holder->beginTransaction();
        self::values($holder, 'SELECT id FROM plans WHERE id = 1 FOR UPDATE');
        $run = $this->startRun('down --lock-timeout=none', self::DEVELOPMENT);
        $administrator = $this->administrator($engine, self::DATABASE);
        $this->assertTrue(self::soon(static fn (): bool => self::values($administrator, match ($engine) {
            Engine::MariaDB => "SELECT COUNT(*) FROM information_schema.processlist WHERE info LIKE 'UPDATE%' AND time_ms > 100",
            Engine::PostgreSQL => 'SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted',
        }) === [1]));

        return [$run, $holder];
    }

    /** Makes the database, with a table that a first migration made. */
    private function plans(Engine $engine): PDO
    {
        $this->make($engine);
        $this->table('00_plans');
        $this->migrate();

        return $this->connect($engine, self::DATABASE, self::USER);
    }

    /**
     * Writes a migration that can stop between two of its steps. PostgreSQL runs any other in a transaction.
     *
     * @param null|string $down the body of its `down()`, or null when it has none
     */
    private function step(string $body, ?string $down = null, string $name = '01_change'): MigrationFile
    {
        return $this->build($name, $body, $this->engine() === Engine::MariaDB ? Migration::class : NonTransactionalMigration::class, $down);
    }

    /** Applies the one that stops, in production. */
    private function stop(): MigrationFile
    {
        $file = $this->step(self::STOPS);
        $this->assertSame([ExitCode::Failed, ['later.id', 'plans.id', 'plans.price']], [$this->type('migrate')[0], $this->columns()]);

        return $file;
    }

    /** @return list<mixed> every column of the database, with its table, but for the history */
    private function columns(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT CONCAT(table_name, '.', column_name) FROM information_schema.columns WHERE table_name <> 'migrations_history' AND table_schema = "
            . ($this->engine() === Engine::MariaDB ? 'DATABASE()' : "'public'") . ' ORDER BY 1');
    }

    /** The last attempt, as {@see self::attempts()} gives it. */
    private function last(): mixed
    {
        return array_slice($this->attempts(), -1)[0] ?? null;
    }

    /** @return array{list<mixed>, list<mixed>, list<mixed>} what a migration of these tests changes */
    private function snapshot(): array
    {
        $administrator = $this->administrator($this->engine(), self::DATABASE);

        return [$this->tables(), self::values($administrator, 'SELECT id FROM notes ORDER BY id'), self::values($administrator, "SELECT CONCAT(id, ': ', price) FROM plans ORDER BY id")];
    }
}
