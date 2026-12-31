<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use Composer\InstalledVersions;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;

use function file_get_contents;
use function putenv;
use function rename;
use function unlink;

/**
 * What each command does with a database when a new release writes other SQL for what ran there, before the
 * project accepts it and after.
 *
 * @internal
 */
#[CoversNothing] // it proves what the next run does on the servers; what is accepted is the unit suite's
#[Group('database')]
final class AcceptTest extends CommandTestCase
{
    /** They leave out what a column has when nothing is said, as a new release of rak200/sql-builder can. */
    private const string PLANS = "\$null = getenv('MIGRATIONS_TEST') === false ? ' NULL' : ''; \$sql = \"CREATE TABLE plans (id INT{\$null})\"; yield new RawSql(\$sql, \$sql);";

    private const string PRICE = "\$null = getenv('MIGRATIONS_TEST') === false ? ' NULL' : ''; \$sql = \"ALTER TABLE plans ADD COLUMN price INT{\$null}\"; yield new RawSql(\$sql, \$sql);";

    protected function tearDown(): void
    {
        putenv('MIGRATIONS_TEST');
        parent::tearDown();
    }

    /** One that was there before the new release, one that was built with it, and the code of before again. */
    #[DataProvider('engines')]
    public function testWhatIsAcceptedOnceSettlesEveryDatabase(Engine $engine): void
    {
        $this->upgrade($engine);

        $this->assertSame([ExitCode::Failed, ExitCode::Failed, ExitCode::Failed], [$this->type('status --check')[0], $this->type('migrate')[0], $this->type('accept --all')[0]]);
        $this->assertFileDoesNotExist("{$this->folder->path}/migrations.accepted.json");
        [$code, $out, $err] = $this->type('accept --all', calls: self::DEVELOPMENT);
        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertStringEndsWith("\n\nAccepted: 2. Warnings: 0. Errors: 0.\n\nThis file says so, and goes with the code to every database:\n\n  PROJECT/migrations.accepted.json\n", $out);
        $this->assertSame(['plans 1 up done 1/1', 'price 1 up done 1/1'], $this->attempts(), 'It writes nothing there.');

        // In production too, which is what it is with no word of development.
        $this->assertStringContainsString("applied  YYYY-MM-DD HH:MM UTC  20260101000000_plans (other SQL now, accepted)\napplied  YYYY-MM-DD HH:MM UTC  20260101000001_price (other SQL now, accepted)\npending                        20260101000002_notes\n", $this->type('status')[1]);
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('migrate')[0], $this->type('status --check')[0]]);
        $this->assertSame(['plans 1 up done 1/1', 'price 1 up done 1/1', 'notes 2 up done 1/1'], $this->attempts());

        // The code of before has no such file.
        $accepted = (string) file_get_contents("{$this->folder->path}/migrations.accepted.json");
        unlink("{$this->folder->path}/migrations.accepted.json");
        putenv('MIGRATIONS_TEST');
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('migrate')[0], $this->type('status --check')[0]]);

        $this->tearDown();
        $this->setUp();
        $this->make($engine);
        $this->project();
        $this->folder->write('migrations.accepted.json', $accepted);
        putenv('MIGRATIONS_TEST=1');
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('migrate')[0], $this->type('status --check')[0]]);
        $this->assertStringNotContainsString('accepted', $this->type('status')[1]);

        // It holds the other way round too, where the new code is there before the new release.
        putenv('MIGRATIONS_TEST');
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('migrate')[0], $this->type('status --check')[0]]);
        $this->assertStringContainsString("20260101000001_price (other SQL now, accepted)\n", $this->type('status')[1]);
    }

    #[DataProvider('engines')]
    public function testAnEditThatChangesTheSqlStopsARunAcceptedOrNot(Engine $engine): void
    {
        $this->upgrade($engine);
        $edited = "\$sql = 'ALTER TABLE plans ADD COLUMN price BIGINT'; yield new RawSql(\$sql, \$sql);";

        $this->build('01_price', $edited);
        [$code, $out] = $this->type('accept 20260101000001', calls: self::DEVELOPMENT);
        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString("\n\nerror: PROJECT/migrations/20260101000001_price.php gives other SQL than what ran. It was edited since, ", $out);

        $this->build('01_price', self::PRICE);
        $this->assertSame(ExitCode::Done, $this->type('accept --all', calls: self::DEVELOPMENT)[0]);
        $this->build('01_price', '// What it costs. ' . "\n" . self::PRICE);
        $this->assertSame(ExitCode::Pending, $this->type('status --check')[0]);

        $this->build('01_price', $edited);
        $this->assertSame([ExitCode::Failed, ExitCode::Failed], [$this->type('status --check')[0], $this->type('migrate')[0]]);
        $this->assertSame(['plans 1 up done 1/1', 'price 1 up done 1/1'], $this->attempts());
    }

    /** What a run undoes is what ran, with a `down()` that can be written after the other was accepted. */
    #[DataProvider('engines')]
    public function testDownRunsWhatWasRecordedOfTheSqlThatRan(Engine $engine): void
    {
        $person = $this->upgrade($engine);
        $this->assertSame(ExitCode::Done, $this->type('accept --all', calls: self::DEVELOPMENT)[0]);
        $this->assertSame(ExitCode::Failed, $this->type('down', calls: self::DEVELOPMENT)[0], 'Nothing undoes it yet.');

        $sql = 'ALTER TABLE plans DROP COLUMN price';
        $this->build('01_price', self::PRICE, down: "yield new RawSql('{$sql}', '{$sql}');");
        $this->assertStringContainsString('Nothing was recorded to undo 20260101000001_price, and its file gives that now. resolve takes --applied=20260101000001, and records it.', $this->type('down', calls: self::DEVELOPMENT)[2]);
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nRecorded: what undoes 20260101000001_price. None of its SQL ran.\n", ''], $this->type('resolve --applied=20260101000001', calls: self::DEVELOPMENT));
        $this->assertStringContainsString("20260101000001_price (recorded by resolve, other SQL now, accepted)\n", $this->type('status')[1]);
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000001_price\n  Undone in N s.\n\nUndone: 1.\n", ''], $this->type('down', calls: self::DEVELOPMENT));

        $this->assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $this->assertSame(['price 1 up done 1/1', 'price 1 up done 0/1', 'price 1 down done 1/1', 'price 2 up done 1/1'], $this->attempts('price'));
        // It says which release wrote the SQL of each one, and not which one was there when it ran.
        $this->assertSame(['0.20.0', '0.20.0', '0.20.0', InstalledVersions::getPrettyVersion('rak200/sql-builder')], self::values($person, "SELECT sql_builder_version FROM {$this->history()} WHERE name = 'price' ORDER BY id"));
        $this->assertStringContainsString("applied  YYYY-MM-DD HH:MM UTC  20260101000001_price\n", $this->type('status')[1]);
        $this->assertSame(ExitCode::Done, $this->type('status --check')[0]);
    }

    /** Else it would run again, as the pending one that its new name makes of it. */
    #[DataProvider('engines')]
    public function testOneRenamedAfterItWasAcceptedIsNoticed(Engine $engine): void
    {
        $this->upgrade($engine);
        $this->assertSame(ExitCode::Done, $this->type('accept --all', calls: self::DEVELOPMENT)[0]);
        rename("{$this->folder->path}/migrations/20260101000001_price.php", "{$this->folder->path}/migrations/20260101000003_cost.php");

        $this->assertStringContainsString("renamed                        20260101000003_cost\n", $this->type('status')[1]);
        $this->assertSame(ExitCode::Failed, $this->type('migrate')[0]);
        $this->assertSame(['plans 1 up done 1/1', 'price 1 up done 1/1'], $this->attempts());
    }

    /** With its history in another place, all of them would run again. */
    #[DataProvider('engines')]
    public function testTheHistoryOfThisProjectIsKnownByTheSqlThatIsAccepted(Engine $engine): void
    {
        $this->upgrade($engine);
        $this->assertSame(ExitCode::Done, $this->type('accept --all', calls: self::DEVELOPMENT)[0]);

        [$code, , $err] = $this->type('migrate', calls: "->history('other')");

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString(', in the same database, says that 20260101000000_plans ran, with the same SQL. If that was the history of this project, its migrations would all run again.', $err);
        $this->assertSame(['plans 1 up done 1/1', 'price 1 up done 1/1'], $this->attempts());
    }

    /**
     * A database where two migrations ran with the SQL of an older release, and a third one that is pending.
     *
     * @return PDO a connection of a person who has every right on it
     */
    private function upgrade(Engine $engine): PDO
    {
        $person = $this->make($engine);
        $this->project();
        self::assertSame(ExitCode::Done, $this->type('migrate')[0]);
        $person->exec("UPDATE {$this->history()} SET sql_builder_version = '0.20.0'");
        putenv('MIGRATIONS_TEST=1');
        $this->file('02_notes', 'CREATE TABLE notes (id INT)');

        return $person;
    }

    private function project(): void
    {
        $this->build('00_plans', self::PLANS);
        $this->build('01_price', self::PRICE);
    }
}
