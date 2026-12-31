<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Console;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\RecordedSql;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\Tests\Fixtures\Processes;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use RuntimeException;

use function array_filter;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_values;
use function chdir;
use function count;
use function explode;
use function file_get_contents;
use function getcwd;
use function getmypid;
use function glob;
use function implode;
use function json_decode;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function unlink;
use function var_export;

/**
 * @internal
 */
#[CoversClass(Console::class)]
final class ConsoleTest extends TestCase
{
    private const string HELP = <<<'TEXT'
        bin/migrations make <name> [--module=<module>] [--config=<file>]
            Writes a new migration, and prints its path.

        bin/migrations sql [--target=<engine>] [--config=<file>]
            Prints the SQL of every migration, for one of the servers: mariadb or pgsql.

        bin/migrations lint [--config=<file>]
            Checks every migration for every server, and warns of what is risky. It exits 1 for an error.

        bin/migrations migrate [--connection=<name>] [--dry-run] [--lock-timeout=<limit>] [--allow-out-of-order=<versions>] [-v] [--config=<file>]
            Applies the migrations that are pending. A person at a terminal is asked first, unless the policy file says that the environment is for development. With --dry-run, it prints their SQL and runs nothing. A statement waits for a lock as long as the policy file says, or --lock-timeout=, such as 10s or none. It exits 1 when something is wrong, and 4 when another session is in the way.

        bin/migrations down [--connection=<name>] [--to=<version|none>] [--batch] [--dry-run] [--lock-timeout=<limit>] [-v] [--config=<file>]
            Undoes the last migration that was applied, with what was recorded then. With --batch, it undoes all that the last run applied, and with --to= all that was applied after a version, or everything with none. In an environment for development, it also undoes what ran of one that stopped between two steps. A person at a terminal is asked first. In production there has to be one, --to= has to say what stays, and nothing that can erase data is undone, unless the policy file turns that rule off. With --dry-run, it prints the SQL and runs nothing. --lock-timeout= and how it exits are as in migrate.

        bin/migrations status [--connection=<name>] [--check] [-v] [--config=<file>]
            Says which migrations a database has, and which are pending. With --check, it exits 3 when some are, and 1 when something would stop a run.

        bin/migrations resolve [--connection=<name>] [--applied=<version>] [--rolled-back=<version>] [-v] [--config=<file>]
            Shows what ran of a migration that stopped halfway, and exits 1 when there is one. With --applied=, it records that the database has a migration, and with --rolled-back= that it does not. None of its SQL runs. In production, only a person at a terminal can say so.

        bin/migrations baseline [--connection=<name>] --to=<version|none> [-v] [--config=<file>]
            For a database that is older than its migrations. It records that the database has each one up to a version, or none of them, and lists them. None of their SQL runs. In production, only a person at a terminal can say so.

        bin/migrations accept [<version>] [--all] [--connection=<name>] [-v] [--config=<file>]
            Shows each migration that ran and gives other SQL now, such as after a new release of rak200/sql-builder, and exits 1 when there is one. With a version, it accepts the new SQL of that one in the place of what ran. With --all, it accepts that of every one that ran with the SQL of another release. It says so in a file beside the policy file, which goes with the code to every database, and it changes none of them. It takes no migration that was edited. In production, it only shows them.

        bin/migrations watch [--connection=<name>] [-v] [--config=<file>]
            Says what a run is doing on the server, and what it waits for, until it ends.

        bin/migrations cancel [--connection=<name>] [-v] [--config=<file>]
            Stops the run that is going on, and its statement on the server.

        The policy file says where the migrations are, for which servers, and how to connect. It is migrations.php in the current folder, unless --config= says another. With -v, a failure to connect shows what the driver says of it, which can name the user and the server.

        TEXT;

    /** A run that does nothing now, as the server shows it. */
    private const string IDLE = "[['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => null, 'statement' => null, 'seconds' => '0', 'waits' => 0]]";

    /** The answers that a run needs to write its history. */
    private const string RUN = "'SELECT t.table_name' => [], 'SELECT GET_LOCK' => 1, 'INSERT INTO `app`.`migrations_history`' => 1, 'UPDATE `app`.`migrations_history`' => 1, ";

    /** The body of a migration with three statements. The second has what a terminal would obey. */
    private const string THREE = 'yield new RawSql(["SELECT 1", "SELECT \'\x1B[2K\'", "SELECT 3"]);';

    /** What a test starts beside a run. It writes how it was started, and whether it was told that a run began. */
    private const string BESIDE = '[, $folder] = $argv; file_put_contents("{$folder}/typing", implode("\n", [getcwd(), ...array_slice($argv, 2)])); rename("{$folder}/typing", "{$folder}/typed"); if (fgets(STDIN) !== false) { touch("{$folder}/told"); }';

    private TemporaryFolder $folder;

    private string $current;

    /** @var list<int> */
    private array $pauses = [];

    /** @var null|Closure(): string what a person types, or null with no terminal */
    private ?Closure $read = null;

    /** @var list<string> what the console starts beside a run */
    private array $command = [];

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        $this->current = (string) getcwd();
        chdir($this->folder->path);
    }

    protected function tearDown(): void
    {
        chdir($this->current);
        $this->folder->remove();
    }

    public function testMakeWritesAMigrationAndPrintsItsPath(): void
    {
        $this->policy("->targets(pgsql: '18')->folders('migrations')");

        [$code, $out, $err] = $this->type('make', 'AddPlanToUsers');

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertStringEndsWith("_add_plan_to_users.php\n", $out);
        $this->assertSame([rtrim($out)], glob("{$this->folder->path}/migrations/*"));
    }

    public function testMakeWritesInAModule(): void
    {
        $this->policy("->targets(pgsql: '18')->folders('modules/*')");
        $this->folder->mkdir('modules/blog');

        [$code, $out] = $this->type('--module=blog', 'make', 'a');

        $this->assertSame(ExitCode::Done, $code);
        $this->assertStringStartsWith("{$this->folder->path}/modules/blog/", $out);
    }

    public function testMakeSaysWhatItCannotTake(): void
    {
        $this->policy("->targets(pgsql: '18')->folders('modules/*')");
        $this->folder->mkdir('modules/blog');

        $this->assertSame([ExitCode::Usage, '', <<<'TEXT'
            Say which module the migration is for. The project has: blog.

              bin/migrations make <name> [--module=<module>] [--config=<file>]

            TEXT], $this->type('make', 'a'));
        $this->assertSame([], glob("{$this->folder->path}/modules/blog/*"));
    }

    public function testSqlPrintsWhatTheOnlyServerWouldRun(): void
    {
        $this->policy("->targets(pgsql: '18')->folders('migrations')");
        $rows = "Rak200\\SqlBuilder\\Dml\\Insert::create()->into('a')->columns('b')->values('it\\'s ?')";
        $first = $this->folder->migration("yield new RawSql(pgsql: ['SELECT 1', \"SELECT '{}'::jsonb ?? 'a'\"]); yield {$rows};", 'migrations/20260101000000_a.php')->path;
        $second = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 2');", 'migrations/20260102000000_b.php')->path;

        $this->assertSame([ExitCode::Done, <<<TEXT
            -- {$first}
            SELECT 1;
            SELECT '{}'::jsonb ? 'a';
            INSERT INTO "a" ("b") VALUES ('it''s ?');

            -- {$second}
            SELECT 2;


            TEXT, ''], $this->type('sql'));
    }

    public function testSqlPrintsForTheServerItIsTold(): void
    {
        $this->policy("->targets('12.3', '18')->folders('migrations')");
        $this->folder->migration("yield new RawSql('SELECT 1', 'SELECT 2');", 'migrations/20260101000000_a.php');

        $this->assertStringContainsString("\nSELECT 1;\n", $this->type('sql', '--target=mariadb')[1]);
        $this->assertStringContainsString("\nSELECT 2;\n", $this->type('sql', '--target=pgsql')[1]);
    }

    /** @param list<string> $typed */
    #[DataProvider('targets')]
    public function testSqlHasToKnowTheServer(array $typed): void
    {
        $this->policy("->targets('12.3', '18')->folders('migrations')");
        $this->folder->mkdir('migrations');

        $this->assertSame([ExitCode::Usage, '', <<<'TEXT'
            --target= has to say one of the servers in the policy file: mariadb, pgsql.

              bin/migrations sql [--target=<engine>] [--config=<file>]

            TEXT], $this->type('sql', ...$typed));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function targets(): iterable
    {
        yield 'not said' => [[]];

        yield 'one the policy does not have' => [['--target=mysql']];
    }

    public function testSqlPrintsNothingOfAPlanThatIsNotWhole(): void
    {
        $this->policy("->targets(pgsql: '18')->folders('migrations')");
        $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1');", 'migrations/20260101000000_a.php');
        $bad = $this->folder->migration('yield 1;', 'migrations/20260102000000_b.php')->path;

        $this->assertSame([ExitCode::Failed, '', <<<TEXT
            {$bad}, step 1: A step is a builder of a statement, or a RawSql, and this is int.

            When it is corrected, this checks every migration:

              bin/migrations lint

            TEXT], $this->type('sql'));
    }

    public function testSqlPrintsNothingWhenAValueHasNoWrittenForm(): void
    {
        $this->policy("->targets(pgsql: '18')->folders('migrations')");
        $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1'); yield Rak200\\SqlBuilder\\Dml\\Insert::create()->into('a')->values(INF);", 'migrations/20260101000000_a.php');

        [$code, $out, $err] = $this->type('sql');

        $this->assertSame([ExitCode::Failed, ''], [$code, $out]);
        $this->assertStringStartsWith('Cannot quote INF: a float literal must be finite.', $err);
    }

    public function testARuleThatIsOffLetsADropThrough(): void
    {
        $this->folder->migration("yield new RawSql(pgsql: 'DROP TABLE a');", 'migrations/20260101000000_a.php');

        $this->policy("->targets(pgsql: '18')->folders('migrations')");
        $this->assertSame(ExitCode::Failed, $this->type('sql')[0]);
        $this->assertSame(ExitCode::Failed, $this->type('lint')[0]);

        $this->policy("->targets(pgsql: '18')->folders('migrations')->turnOff(Rak200\\Migrations\\Rule::NoDrop)");
        $this->assertSame(ExitCode::Done, $this->type('sql')[0]);
        $this->assertSame(ExitCode::Done, $this->type('lint')[0]);
    }

    public function testLintSaysTheWarningsAndThenTheErrors(): void
    {
        $this->policy("->targets('12.3')->folders('migrations')");
        $bad = $this->folder->migration('yield 1;', 'migrations/20260101000000_a.php')->path;
        $risky = $this->folder->migration("yield new RawSql(['SELECT 1', 'SELECT 2']);", 'migrations/20260102000000_b.php')->path;

        $this->assertSame([ExitCode::Failed, <<<TEXT
            warning: {$risky}: Its 2 statements run outside a transaction, and when one fails the ones before it stay. Give each a migration of its own.

            error: {$bad}, step 1: A step is a builder of a statement, or a RawSql, and this is int.

            Migrations: 2. Warnings: 1. Errors: 1.

            TEXT, ''], $this->type('lint'));
    }

    public function testAWarningAloneIsNoFailure(): void
    {
        $this->policy("->targets('12.3')->folders('migrations')");
        $this->folder->migration("yield new RawSql(['SELECT 1', 'SELECT 2']);", 'migrations/20260101000000_a.php');

        [$code, $out] = $this->type('lint');

        $this->assertSame(ExitCode::Done, $code);
        $this->assertStringEndsWith("Migrations: 1. Warnings: 1. Errors: 0.\n", $out);
    }

    public function testMigrateSaysWhatItApplies(): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260102000000_b.php');
        $this->connections(['default' => 'throw new LogicException()', 'test' => self::database([], more: self::RUN)]);

        [$code, $out, $err] = $this->type('migrate', '--connection=test');

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertMatchesRegularExpression('~^db-1/app, production\n\n20260101000000_a\n  Applied in \d\.\d s\.\n20260102000000_b\n  Applied in \d\.\d s\.\n\nApplied: 2\.\n$~D', $out);
    }

    public function testMigrateSaysWhenThereIsNothingToDo(): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'));
        $gone = self::row($this->folder->migration("yield new RawSql('SELECT 2');", 'then/20260102000000_b.php'));
        $warning = <<<'TEXT'
            warning: These ran, and have no file here:

              20260102000000_b

            Either this code is older than the database, or the files are gone, and a new database would not have what they did.


            TEXT;
        $this->connections(['default' => self::database([$ran, $gone])]);

        $this->assertSame([ExitCode::Done, "db-1/app, production\n\n{$warning}Nothing is pending.\n", ''], $this->type('migrate'));
        // What is no SQL does not go with it, as it can be saved to a file.
        $this->assertSame([ExitCode::Done, "-- db-1/app, production\n\n-- Nothing is pending.\n", $warning], $this->type('migrate', '--dry-run'));
    }

    public function testInProductionAPersonIsAskedFirst(): void
    {
        $this->folder->migration("yield new RawSql(['SELECT 1', 'SELECT 2']);", 'migrations/20260101000000_a.php');
        $this->folder->migration("yield Insert::create()->into('a')->columns('b')->values(1);", 'migrations/20260102000000_b.php', down: "yield new RawSql('DELETE FROM a');");
        $this->connections(['default' => self::database([], more: self::RUN)]);
        $question = <<<'TEXT'
              20260101000000_a, outside a transaction. Statements: 2. Nothing undoes it.
              20260102000000_b, in a transaction. Statements: 1.

            Pending: 2. With --dry-run, it prints their SQL and runs nothing.

            Apply them to db-1/app, production? Type yes:
            TEXT . " \n";

        foreach (["yes\n", " YES\r\n"] as $answer) {
            $this->read = static fn (): string => $answer;
            [$code, $out, $err] = $this->type('migrate');

            $this->assertSame([ExitCode::Done, $question], [$code, $err]);
            $this->assertStringEndsWith("\n\nApplied: 2.\n", $out);
        }

        foreach (["y\n", "no\n", "\n", '', "yes, please\n"] as $answer) {
            $this->read = static fn (): string => $answer;

            $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", "{$question}Nobody said yes, so nothing ran.\n"], $this->type('migrate'));
        }
    }

    public function testThePersonSeesTheWarningsWithTheQuestion(): void
    {
        $gone = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_a.php'));
        $this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260102000000_b.php');
        $this->connections(['default' => self::database([$gone], more: self::RUN)]);
        $this->read = static fn (): string => 'yes';

        [$code, $out, $err] = $this->type('migrate');

        $this->assertSame(ExitCode::Done, $code);
        $this->assertStringStartsWith("db-1/app, production\n\n20260102000000_b\n", $out);
        $this->assertStringStartsWith("warning: These ran, and have no file here:\n\n  20260101000000_a\n", $err);
    }

    /** @param list<string> $typed */
    #[DataProvider('unasked')]
    public function testNobodyIsAskedWhenThereIsNoReasonTo(string $calls, bool $isPending, array $typed, string $last): void
    {
        $this->folder->mkdir('migrations');

        if ($isPending) {
            $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        }

        $this->connections(['default' => self::database([], more: self::RUN)], $calls);
        $this->read = static fn (): never => throw new LogicException('It asked.');

        [$code, $out, $err] = $this->type('migrate', ...$typed);

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertStringEndsWith("\n{$last}\n", $out);
    }

    /** @return iterable<string, array{string, bool, list<string>, string}> */
    public static function unasked(): iterable
    {
        yield 'for development' => ["->development('ci', 'production')", true, [], 'Applied: 1.'];

        yield 'with nothing pending' => ['', false, [], 'Nothing is pending.'];

        yield 'where nothing runs' => ['', true, ['--dry-run'], '-- Pending: 1. Nothing ran.'];
    }

    public function testWhatChangedAfterTheQuestionIsShownAgain(): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->connections(['default' => self::database([], more: self::RUN)]);
        $this->read = function (): string {
            $this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260102000000_b.php');

            return 'yes';
        };

        [$code, $out, $err] = $this->type('migrate', '--lock-timeout=9s');

        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n"], [$code, $out]);
        $this->assertStringEndsWith("Type yes: \nWhat is pending is not what was shown any more, so nothing ran. Another run ended meanwhile, or a file changed.\n\nThis shows what there is now, and asks again:\n\n  bin/migrations migrate --lock-timeout=9s\n", $err);
    }

    #[TestWith(['migrate', 'Applied'])]
    #[TestWith(['down', 'Undone'])]
    public function testARunStartsWatchBesideItBeforeItConnects(string $verb, string $done): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php', down: "yield new RawSql('SELECT 2');");
        $this->folder->mkdir('elsewhere');
        // The process writes that it started. Without that in time, there is no connection.
        $this->connections(
            ['the test' => '(static function () { for ($i = 0; $i < 500 && !is_file(__DIR__ . "/typed"); ++$i) { usleep(10_000); } return is_file(__DIR__ . "/typed") ? ' . self::database($verb === 'down' ? [self::row($file)] : [], more: self::RUN) . ' : throw new LogicException("It connected first."); })()'],
            // As a file that starts an application can do. The process begins where this one was typed.
            '->development("production")->codeVersion(chdir("elsewhere") ? "abc" : null)'
        );
        $this->command = [PHP_BINARY, '-r', self::BESIDE, $this->folder->path];

        [$code, $out, $err] = $this->type($verb, '--connection=the test', '--lock-timeout=9s', '-v');

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertStringEndsWith("\n\n{$done}: 1.\n", $out);
        $this->assertSame("{$this->folder->path}\nwatch\n--beside=php://stdin\n--connection=the test\n--config=migrations.php", file_get_contents("{$this->folder->path}/typed"));
        $this->assertFileExists("{$this->folder->path}/told");
    }

    /**
     * @param bool         $isThere whether there is a migration to apply, or to undo
     * @param list<string> $typed   the verb, and its options
     */
    #[DataProvider('untold')]
    public function testWithNoRunToFollowWatchDoesNotConnect(string $calls, bool $isThere, array $typed, ExitCode $code): void
    {
        $this->folder->mkdir('migrations');
        $file = $isThere ? $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php', down: 'return [];') : null;

        $this->connections(['default' => self::database($file !== null && $typed[0] === 'down' ? [self::row($file)] : [], more: self::RUN)], $calls);
        $this->read = static fn (): string => 'no';
        // It would take 30 s to end by itself.
        $this->command = [PHP_BINARY, '-r', self::BESIDE . ' sleep(30);', $this->folder->path];

        $this->assertSame($code, $this->type(...$typed)[0]);

        $this->assertSame([], Processes::startedBy((int) getmypid()));
        $this->assertFileDoesNotExist("{$this->folder->path}/told");
    }

    /** @return iterable<string, array{string, bool, list<string>, ExitCode}> */
    public static function untold(): iterable
    {
        $noLock = "->development('production')->turnOff(Rule::OneRun)";

        yield 'with nothing pending' => ['', false, ['migrate'], ExitCode::Done];

        yield 'with nothing to undo' => ['', false, ['down', '--to=none'], ExitCode::Done];

        yield 'when nobody says yes' => ['', true, ['migrate'], ExitCode::Failed];

        yield 'when nobody says yes to undo it' => ["->development('production')", true, ['down'], ExitCode::Failed];

        yield 'with no lock to find it by' => [$noLock, true, ['migrate'], ExitCode::Done];

        yield 'with a connection that is not there' => ['', true, ['migrate', '--connection=other'], ExitCode::Usage];
    }

    public function testWhereNothingRunsNoWatchStarts(): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->connections(['default' => self::database([], more: self::RUN)]);
        // PHP throws when it has to start a program with no name.
        $this->command = [''];

        $this->assertSame([ExitCode::Done, ExitCode::Done, ExitCode::Failed], [$this->type('migrate', '--dry-run')[0], $this->type('down', '--dry-run')[0], $this->type('migrate')[0]]);
    }

    public function testBesideItsRunWatchSaysWhatAStatementDoes(): void
    {
        $run = "[['session' => 61, 'user' => 'deployer', 'host' => null, 'shown' => 1, 'sql' => 'ALTER TABLE a FORCE', 'statement' => '5', 'seconds' => '3.2', 'waits' => 1]]";
        // This user may not ask who waits for whom.
        $server = str_replace("['SELECT CONCAT'", '["SELECT\n" => FakePdo::error("42000", 1227), \'SELECT CONCAT\'', self::server($run));
        $this->connections(['default' => 'throw new LogicException()', 'test' => $server]);
        $this->folder->write('told', "\n");

        $this->assertSame([ExitCode::Done, "  ALTER TABLE a FORCE\n    3 s: waiting for a lock.\n", ''], $this->type('watch', '--connection=test', '--beside=told'));
        // Its pause is another, which ends with the input.
        $this->assertSame([], $this->pauses);
    }

    public function testBesideItsRunAFailureOfWatchIsOneLine(): void
    {
        $this->connections(['default' => "throw new PDOException('SQLSTATE[HY000] [1040] Too many connections for deployer')"]);
        $this->folder->write('told', "\n");
        $this->folder->write('untold', '');

        $this->assertSame([ExitCode::Done, "  Nothing says what a statement waits for, since watch failed: The connection 'default' failed: SQLSTATE[HY000] [1040].\n", ''], $this->type('watch', '--beside=told'));
        // One that is not told that a run begins does not connect.
        $this->assertSame([ExitCode::Done, '', ''], $this->type('watch', '--beside=untold'));
    }

    public function testMigrateCanSayWhatItWouldRun(): void
    {
        $insert = "Rak200\\SqlBuilder\\Dml\\Insert::create()->into('a')->columns('b')->values('it\\'s')";
        $first = $this->folder->migration("yield new RawSql(['SELECT 1', 'SELECT 2']); yield {$insert};", 'migrations/20260101000000_a.php')->path;
        $second = $this->folder->migration("yield {$insert};", 'migrations/20260102000000_b.php', down: "yield new RawSql('DELETE FROM a');")->path;
        // A name can be anything, and must not end the comment that says why.
        $third = $this->folder->migration('yield Table::alter("a")->modifyColumn(Column::create("b\nDROP", DataType::Int));', 'migrations/20260103000000_c.php')->path;
        $this->connections(['default' => self::database([], more: "'SELECT t.table_name' => [], 'SELECT GET_LOCK' => new PDOException('It took the lock.'), ")]);

        $this->assertSame([ExitCode::Done, <<<SQL
            -- db-1/app, production

            -- {$first}, outside a transaction
            -- Nothing undoes it. It has no down(), and step 1 gives none: Raw SQL does not say what undoes it.
            SELECT 1;
            SELECT 2;
            INSERT INTO `a` (`b`) VALUES ('it''s');

            -- {$second}, in a transaction
            INSERT INTO `a` (`b`) VALUES ('it''s');

            -- {$third}, outside a transaction
            -- Nothing undoes it. It has no down(), and step 1 gives none: modifyColumn() holds b\\u{A}DROP as it will be, not as it was, so it cannot be reversed; give it the Column it was, as from.
            ALTER TABLE `a` MODIFY COLUMN `b
            DROP` INT NULL;

            -- Pending: 3. Nothing ran.

            SQL, ''], $this->type('migrate', '--dry-run'));
    }

    #[TestWith(['lock_wait_timeout = 2, innodb_lock_wait_timeout = 2,', 'migrate'])]
    #[TestWith(['lock_wait_timeout = 7, innodb_lock_wait_timeout = 7,', 'migrate', '--lock-timeout=7s'])]
    #[TestWith(['lock_wait_timeout = 31536000, innodb_lock_wait_timeout = 100000000,', 'migrate', '--lock-timeout=none'])]
    #[TestWith(['lock_wait_timeout = 7, innodb_lock_wait_timeout = 7,', 'down', '--to=none', '--lock-timeout=7s'])]
    public function testARunWaitsForALockAsLongAsItIsTold(string $limits, string ...$typed): void
    {
        $this->folder->mkdir('migrations');
        $this->connections(['default' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database([], more: self::RUN))]);

        $this->assertSame(ExitCode::Done, $this->type(...$typed)[0]);

        $server = $GLOBALS['server'] ?? null;
        unset($GLOBALS['server']);
        $this->assertInstanceOf(FakePdo::class, $server);
        $this->assertStringContainsString($limits, $server->ran[2][0]);
    }

    public function testMigrateTakesTheLateOnesThatAreNamed(): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $late = $this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260102000000_b.php')->path;
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 3');", 'migrations/20260103000000_c.php'));
        $this->connections(['default' => self::database([$ran], more: self::RUN)]);

        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", <<<TEXT
            No migration runs:

            {$late} is late: 20260103000000_c ran already, and has a later version. If it ran on no database yet, give its file a version of now. If it can run after that one, migrate takes --allow-out-of-order=20260102000000.

            When it is corrected, type this again:

              bin/migrations migrate --allow-out-of-order=20260101000000,20270101000000 -v

            TEXT], $this->type('migrate', '--allow-out-of-order=20260101000000,20270101000000', '-v'));

        $this->assertSame([ExitCode::Done, ''], [($typed = $this->type('migrate', '--allow-out-of-order=20260101000000,20260102000000'))[0], $typed[2]]);
    }

    #[TestWith(['--lock-timeout=1m', "How long a statement waits for a lock is written in seconds, such as 10s, or as none for no limit. '1m' is neither."])]
    #[TestWith(['--allow-out-of-order=20260101000000,b', "A version is a UTC time in 14 digits, such as 20261216143000; 'b' is not."])]
    #[TestWith(['--allow-out-of-order=20260101000000,', "A version is a UTC time in 14 digits, such as 20261216143000; '' is not."])]
    public function testMigrateSaysWhatItCannotTake(string $typed, string $message): void
    {
        $this->connections(['default' => 'throw new LogicException("It connected.")']);

        $this->assertSame([ExitCode::Usage, '', <<<TEXT
            {$message}

              bin/migrations migrate [--connection=<name>] [--dry-run] [--lock-timeout=<limit>] [--allow-out-of-order=<versions>] [-v] [--config=<file>]

            TEXT], $this->type('migrate', $typed));
    }

    #[TestWith(['migrate', "db-1/app, production\n\n"])]
    #[TestWith(['migrate', '', '--dry-run'])]
    public function testMigrateEndsAtOnceWhenARunIsGoingOn(string $verb, string $said, string ...$typed): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->connections(['test' => self::database([], self::IDLE, more: "'SELECT GET_LOCK' => 0, ")]);

        $this->assertSame([ExitCode::Busy, $said, <<<'TEXT'
            Another run is going on in db-1/app, so nothing ran. It is of deployer, in session 61.

            This says when the run ends:

              bin/migrations watch --connection=test

            TEXT], $this->type($verb, '--connection=test', '--lock-timeout=none', ...$typed));
    }

    /**
     * @param string $steps the statements of the migration
     * @param string $error what one of them ends in
     * @param string $said  what it says of that
     * @param string $next  what it says to type
     */
    #[DataProvider('failures')]
    public function testMigrateSaysWhatIsLeftOfAMigrationThatFailed(string $steps, string $error, string $said, string $next, ExitCode $code): void
    {
        $path = $this->folder->migration("yield new RawSql([{$steps}]);", 'migrations/20260101000000_a.php')->path;
        $this->connections(['test' => self::database([], more: "'ALTER TABLE b' => {$error}, " . self::RUN)]);

        [$ended, , $err] = $this->type('migrate', '--connection=test', '--allow-out-of-order=20260101000000');

        $this->assertSame([$code, "{$path}, {$said}\n\n  ALTER TABLE b FORCE\n\nIt failed.\n\n{$next}\n"], [$ended, $err]);
        $this->assertSame($code === ExitCode::Busy ? [1000000, 2000000, 4000000] : [], $this->pauses);
    }

    /** @return iterable<string, array{string, string, string, string, ExitCode}> */
    public static function failures(): iterable
    {
        $undone = 'step 1: It failed, and nothing of the migration is left.';
        $again = 'bin/migrations migrate --connection=test --allow-out-of-order=20260101000000';

        yield 'nothing' => ["'ALTER TABLE b FORCE'", "FakePdo::error('42S02', 1146)", $undone, "When it is corrected, type this again:\n\n  {$again}", ExitCode::Failed];

        yield 'nothing, since another session had a lock' => ["'ALTER TABLE b FORCE'", "FakePdo::error('HY000', 1205)", $undone, "Another session has a lock that it needs. When that one ends, type this again:\n\n  {$again}", ExitCode::Busy];

        $halfway = 'step 1: It failed, and a part of the migration is there, or can be. Before this statement, 1 of 2 ran. Until someone settles it with resolve, no migration runs.';
        $resolve = "This shows what ran of it, and how to settle it:\n\n  bin/migrations resolve --connection=test";

        yield 'a part' => ["'SELECT 1', 'ALTER TABLE b FORCE'", "FakePdo::error('42S02', 1146)", $halfway, $resolve, ExitCode::Failed];
    }

    /** @param string $table what cannot be done to the history */
    #[TestWith(['INSERT INTO', 'Nothing of it ran, since the history could not be written.', 'This says what the history has of it:', 'status'])]
    #[TestWith(['UPDATE', 'It ran, and that could not be written to the history. Until someone settles it with resolve, no migration runs.', 'This shows what ran of it, and how to settle it:', 'resolve'])]
    public function testMigrateSaysWhereToLookWhenTheHistoryCannotBeWritten(string $table, string $said, string $what, string $verb): void
    {
        $this->folder->migration("yield new RawSql('ALTER TABLE b FORCE');", 'migrations/20260101000000_a.php');
        $this->connections(['default' => self::database([], more: self::RUN . "'{$table} `app`.`migrations_history`' => FakePdo::error('42000', 1142), ")]);

        [$code, , $err] = $this->type('migrate');

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString(": {$said}\n\n", $err);
        $this->assertStringEndsWith("\n\nIt failed.\n\n{$what}\n\n  bin/migrations {$verb}\n", $err);
    }

    public function testALockThatEndedAMigrationHalfwayIsNoReasonToTypeItAgain(): void
    {
        $this->folder->migration("yield new RawSql(['SELECT 1', 'ALTER TABLE b FORCE']);", 'migrations/20260101000000_a.php');
        $this->connections(['default' => self::database([], more: "'ALTER TABLE b' => FakePdo::error('HY000', 1205), " . self::RUN)]);

        [$code, , $err] = $this->type('migrate');

        $this->assertSame([ExitCode::Failed, [1000000, 2000000, 4000000]], [$code, $this->pauses]);
        $this->assertStringEndsWith("\n\nThis shows what ran of it, and how to settle it:\n\n  bin/migrations resolve\n", $err);
    }

    /** Whatever the statement failed with, a lock included. */
    #[TestWith(["FakePdo::error('42S02', 1146)"])]
    #[TestWith(["FakePdo::error('HY000', 1205)"])]
    public function testInDevelopmentMigrateSaysThatDownUndoesWhatIsThere(string $error): void
    {
        $path = $this->folder->migration("yield Table::create('a')->column(Column::create('id', DataType::Int)); yield new RawSql('ALTER TABLE b FORCE');", 'migrations/20260101000000_a.php')->path;
        $this->connections(['test' => self::database([], more: "'ALTER TABLE b' => {$error}, " . self::RUN)], '->development("production")');

        [$code, , $err] = $this->type('migrate', '--connection=test', '--lock-timeout=9s', '--allow-out-of-order=20260101000000', '--config=migrations.php');

        $this->assertSame([ExitCode::Failed, <<<TEXT
            {$path}, step 2: It failed, and a part of the migration is there. Before this statement, 1 of 2 ran. Until down undoes that part, or someone settles it with resolve, no migration runs.

              ALTER TABLE b FORCE

            It failed.

            This undoes what is there of it:

              bin/migrations down --connection=test --lock-timeout=9s --config=migrations.php

            TEXT], [$code, $err]);
    }

    /**
     * @param list<string> $typed
     * @param list<string> $names of what it undoes, in that order
     */
    #[TestWith([[], ['c']])]
    #[TestWith([['--batch'], ['c', 'b']])]
    #[TestWith([['--to=20260101000000'], ['c', 'b']])]
    #[TestWith([['--to=20260103000000'], []])]
    #[TestWith([['--to=none'], ['c', 'b', 'a']])]
    public function testInDevelopmentDownUndoesWhatItIsToldAtOnce(array $typed, array $names): void
    {
        $rows = [];

        foreach (['a' => 1, 'b' => 2, 'c' => 2] as $name => $batch) {
            $file = $this->folder->migration("yield new RawSql('SELECT 1');", '2026010' . (count($rows) + 1) . "000000_{$name}.php", down: "yield new RawSql('DROP TABLE {$name}');");
            $rows[] = self::row($file, ['batch' => $batch]);
        }

        $this->folder->mkdir('migrations');
        $this->connections(
            ['default' => 'throw new LogicException()', 'test' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database($rows, more: self::RUN))],
            '->development("production")'
        );

        [$code, $out, $err] = $this->type('down', '--connection=test', ...$typed);

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertMatchesRegularExpression(
            '~^db-1/app, production\n\n'
            . ($names === [] ? 'There is nothing to undo' : implode('', array_map(static fn (string $name): string => "2026010\\d000000_{$name}\\n  Undone in \\d\\.\\d s\\.\\n", $names)) . '\nUndone: ' . count($names))
            . '\.\n$~D',
            $out
        );
        $this->assertSame(array_map(static fn (string $name): array => [$name, 'down'], $names), array_map(static fn (array $row): array => array_slice($row, 2), self::added()));
    }

    /** @param list<string> $typed */
    #[DataProvider('undone')]
    public function testAPersonAtATerminalSeesWhatUndoesThem(string $calls, array $typed, string $shown): void
    {
        $body = "yield new RawSql('SELECT 1');";
        $rows = [
            self::row($this->folder->migration($body, 'blog/20260101000000_a.php', down: "yield Table::alter('a')->dropIndex('b');"), ['module' => 'blog']),
            self::row($this->folder->migration($body, 'then/20260102000000_b.php', down: 'return [];')),
            self::row($this->folder->migration($body, 'then/20260103000000_c.php', down: "yield new RawSql(['SELECT 2', \"SELECT '\x1B[2K'\"]);")),
        ];
        $this->folder->mkdir('migrations');
        $this->connections(['default' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database($rows, more: self::RUN))], $calls);
        $question = "{$shown}\n\nUndo them in db-1/app, production? Type yes: \n";

        $this->read = static fn (): string => "no\n";
        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", "{$question}Nobody said yes, so nothing was undone.\n"], $this->type('down', ...$typed));
        $this->assertSame([], self::added());

        $this->read = static fn (): string => "yes\n";
        [$code, $out, $err] = $this->type('down', ...$typed);
        $count = count(self::added());
        $this->assertSame([ExitCode::Done, $question], [$code, $err]);
        $this->assertStringStartsWith("db-1/app, production\n\n20260103000000_c\n  Undone in ", $out);
        $this->assertStringEndsWith("\n\nUndone: {$count}.\n", $out);
        $this->assertStringEndsWith("To undo: {$count}.", $shown);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function undone(): iterable
    {
        $last = "-- 20260103000000_c: this undoes it, outside a transaction, and can erase data.\nSELECT 2;\nSELECT '\\u{1B}[2K';\n\n";
        $rest = "-- 20260102000000_b: there is nothing to undo.\n\n-- blog/20260101000000_a: this undoes it, outside a transaction.\nALTER TABLE `a` DROP INDEX `b`;\n\n";

        yield 'in development' => ['->development("production")', [], "{$last}To undo: 1."];

        yield 'in production, where the rule against erasing is off' => ['->turnOff(Rule::NoDrop)', ['--to=none'], "{$last}{$rest}To undo: 3."];
    }

    public function testAPersonSeesOfWhichOneOnlyAPartIsThere(): void
    {
        $body = "yield new RawSql('SELECT 1');";
        $rows = [
            self::row($this->folder->migration($body, 'then/20260101000000_a.php', down: 'return [];')),
            self::row($this->folder->migration($body, 'then/20260102000000_b.php', down: "yield new RawSql('DROP TABLE b');"), ['state' => 'stopped', 'flags' => '["between steps"]']),
        ];
        $this->folder->mkdir('migrations');
        $this->connections(['default' => self::database($rows, more: self::RUN)], '->development("production")');
        $shown = "-- 20260102000000_b stopped halfway: this undoes what is there of it, outside a transaction, and can erase data.\nDROP TABLE b;\n\n-- 20260101000000_a: there is nothing to undo.\n\n";

        $this->assertSame([ExitCode::Done, "-- db-1/app, production\n\n{$shown}-- To undo: 2. Nothing ran.\n", ''], $this->type('down', '--to=none', '--dry-run'));

        $this->read = static fn (): string => 'no';
        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", "{$shown}To undo: 2.\n\nUndo them in db-1/app, production? Type yes: \nNobody said yes, so nothing was undone.\n"], $this->type('down', '--to=none'));
    }

    public function testInProductionWithNoTerminalNothingIsUndone(): void
    {
        $this->folder->mkdir('migrations');
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_a.php', down: 'return [];'));
        $this->connections(['default' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database([$ran], more: self::RUN))]);

        $this->assertSame([
            ExitCode::Failed,
            "db-1/app, production\n\n",
            "The policy file does not say that production is for development, so a person has to say this at a terminal, and there is none here. Nothing was undone.\n",
        ], $this->type('down', '--to=none'));
        $this->assertSame([], self::added());
    }

    /** Typed twice, any other would undo more the second time. */
    #[TestWith([])]
    #[TestWith(['--batch'])]
    public function testInProductionDownNeedsTheVersionThatStays(string ...$typed): void
    {
        $this->connections(['default' => self::database([])]);
        $this->read = static fn (): never => throw new LogicException('It asked.');

        $this->assertSame([ExitCode::Usage, '', <<<'TEXT'
            The policy file does not say that production is for development, so down needs --to= there, with the version of the last migration that stays, or none.

              bin/migrations down [--connection=<name>] [--to=<version|none>] [--batch] [--dry-run] [--lock-timeout=<limit>] [-v] [--config=<file>]

            TEXT], $this->type('down', ...$typed));
    }

    public function testInProductionWhatCanEraseDataIsNotUndone(): void
    {
        $this->folder->mkdir('migrations');
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_a.php', down: "yield new RawSql('DROP TABLE a');"));
        $this->connections(['default' => self::database([$ran], more: self::RUN)]);
        $this->read = static fn (): never => throw new LogicException('It asked.');

        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", <<<'TEXT'
            Nothing was undone:

            What undoes 20260101000000_a can erase data. The policy file does not say that production is for development, so that takes Rule::NoDrop off there.

            When it is corrected, type this again:

              bin/migrations down --to=none

            TEXT], $this->type('down', '--to=none'));
    }

    /** @param list<string> $typed */
    #[TestWith([['--to=20260101000000'], "db-1/app, production\n\nThere is nothing to undo.\n"])]
    #[TestWith([['--to=20260101000000', '--dry-run'], "-- db-1/app, production\n\n-- There is nothing to undo.\n"])]
    public function testWithNothingToUndoNobodyIsAsked(array $typed, string $out): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'));
        $this->connections(['default' => self::database([$ran], more: self::RUN)]);
        $this->read = static fn (): never => throw new LogicException('It asked.');

        $this->assertSame([ExitCode::Done, $out, ''], $this->type('down', ...$typed));
    }

    public function testDownCanSayWhatItWouldRun(): void
    {
        $body = "yield new RawSql('SELECT 1');";
        $rows = [
            self::row($this->folder->migration($body, 'migrations/20260101000000_a.php', down: "yield Table::alter('a')->dropIndex('b');")),
            self::row($this->folder->migration($body, 'migrations/20260102000000_b.php', down: "yield Update::create()->table('a')->set('b', 'it\\'s'); yield Update::create()->table('a')->set('b', 1);")),
        ];
        $this->folder->migration($body, 'migrations/20260102000000_b.php', down: "yield new RawSql('SELECT 2');");
        $this->connections(['default' => self::database($rows, more: "'SELECT t.table_name' => [], 'SELECT GET_LOCK' => new PDOException('It took the lock.'), ")], '->turnOff(Rule::NoDrop)');
        $this->read = static fn (): never => throw new LogicException('It asked.');
        $last = <<<'SQL'
            -- 20260102000000_b: this undoes it, in a transaction, and can erase data.
            UPDATE `a` SET `b` = 'it''s';
            UPDATE `a` SET `b` = 1;


            SQL;
        // What is no SQL does not go with it, as it can be saved to a file.
        $warning = "warning: 20260102000000_b has something else in its file to undo it now, and what was recorded when it was applied is what runs. resolve takes --applied=20260102000000, and records what the file gives.\n\n";

        // Nothing runs, so production needs no version here.
        $this->assertSame([ExitCode::Done, "-- db-1/app, production\n\n{$last}-- To undo: 1. Nothing ran.\n", $warning], $this->type('down', '--dry-run'));
        $this->assertSame([ExitCode::Done, <<<SQL
            -- db-1/app, production

            {$last}-- 20260101000000_a: this undoes it, outside a transaction.
            ALTER TABLE `a` DROP INDEX `b`;

            -- To undo: 2. Nothing ran.

            SQL, $warning], $this->type('down', '--dry-run', '--to=none'));
    }

    public function testAPersonSeesTheWarningsOfWhatUndoesThemWithTheQuestion(): void
    {
        $body = "yield new RawSql('SELECT 1');";
        $ran = self::row($this->folder->migration($body, 'migrations/20260101000000_a.php', down: 'return [];'));
        $this->folder->migration($body, 'migrations/20260101000000_a.php', down: "yield new RawSql('SELECT 2');");
        $this->connections(['default' => self::database([$ran], more: self::RUN)], '->development("production")');
        $warning = 'warning: 20260101000000_a has something else in its file to undo it now';

        // With nobody to ask, they go where the rest does.
        [, $out, $err] = $this->type('down');
        $this->assertStringStartsWith("db-1/app, production\n\n{$warning}", $out);
        $this->assertSame('', $err);

        $this->read = static fn (): string => 'yes';
        [$code, $out, $err] = $this->type('down');
        $this->assertSame(ExitCode::Done, $code);
        $this->assertStringStartsWith("db-1/app, production\n\n20260101000000_a\n", $out);
        $this->assertStringStartsWith($warning, $err);
    }

    public function testWhatWasAppliedAfterTheQuestionIsShownAgain(): void
    {
        $body = "yield new RawSql('SELECT 1');";
        $this->folder->mkdir('migrations');
        $rows = [
            self::row($this->folder->migration($body, 'then/20260101000000_a.php', down: 'return [];')),
            self::row($this->folder->migration($body, 'then/20260102000000_b.php', down: 'return [];')),
        ];
        $later = "'SELECT h.' => FakePdo::series(" . var_export([$rows[0]], true) . ', ' . var_export($rows, true) . '), ';
        $this->connections(['default' => self::database([$rows[0]], more: self::RUN . $later)]);
        $this->read = static fn (): string => 'yes';

        [$code, $out, $err] = $this->type('down', '--to=none', '--lock-timeout=9s');

        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n"], [$code, $out]);
        $this->assertStringEndsWith("Type yes: \nWhat would be undone is not what was shown any more, so nothing was undone. Another run ended meanwhile.\n\nThis shows what there is now, and asks again:\n\n  bin/migrations down --to=none --lock-timeout=9s\n", $err);
    }

    #[TestWith(['', '--to and --batch each say what to undo, so it takes one of them.', '--to=none', '--batch'])]
    #[TestWith(['', "A version is a UTC time in 14 digits, such as 20261216143000; 'all' is not.", '--to=all'])]
    #[TestWith(['', "How long a statement waits for a lock is written in seconds, such as 10s, or as none for no limit. '1m' is neither.", '--lock-timeout=1m'])]
    #[TestWith(['', 'No migration 20260102000000 is applied, so nothing tells which ones ran after it. status shows the ones that are.', '--to=20260102000000', '--dry-run'])]
    #[TestWith(["db-1/app, production\n\n", 'No migration 20260102000000 is applied, so nothing tells which ones ran after it. status shows the ones that are.', '--to=20260102000000'])]
    public function testDownSaysWhatItCannotTake(string $out, string $message, string ...$typed): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'));

        // The first is refused before a person is asked, and the second where nobody is.
        foreach (['', '->development("production")'] as $calls) {
            $this->connections(['default' => self::database([$ran], more: self::RUN)], $calls);

            $this->assertSame([ExitCode::Usage, $out, <<<TEXT
                {$message}

                  bin/migrations down [--connection=<name>] [--to=<version|none>] [--batch] [--dry-run] [--lock-timeout=<limit>] [-v] [--config=<file>]

                TEXT], $this->type('down', ...$typed));
        }
    }

    #[TestWith(["db-1/app, production\n\n", '--to=none'])]
    #[TestWith(['', '--dry-run'])]
    public function testDownEndsAtOnceWhenARunIsGoingOn(string $said, string $typed): void
    {
        $this->folder->mkdir('migrations');
        $this->connections(['test' => self::database([], self::IDLE, more: "'SELECT GET_LOCK' => 0, ")]);

        $this->assertSame([ExitCode::Busy, $said, <<<'TEXT'
            Another run is going on in db-1/app, so nothing was undone. It is of deployer, in session 61.

            This says when the run ends:

              bin/migrations watch --connection=test

            TEXT], $this->type('down', '--connection=test', $typed));
    }

    /**
     * @param string $down the statements that undo the migration
     * @param string $more what one of them ends in, and what else is not as it should be
     * @param string $said what it says of that, before the statement when it is at one
     * @param string $next what it says to type
     */
    #[DataProvider('unfinished')]
    public function testDownSaysWhatIsLeftOfOneThatFailed(string $down, string $more, string $said, string $next, ExitCode $code): void
    {
        $this->folder->mkdir('migrations');
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_a.php', down: "yield new RawSql([{$down}]);"), ['module' => 'my blog']);
        $this->connections(['test' => self::database([$ran], more: self::RUN . $more)], '->development("production")');

        [$ended, , $err] = $this->type('down', '--connection=test', '--batch', '--config=migrations.php');

        $this->assertSame([$code, "my blog/20260101000000_a{$said}\n\nIt failed.\n\n{$next}\n"], [$ended, $err]);
    }

    /** @return iterable<string, array{string, string, string, string, ExitCode}> */
    public static function unfinished(): iterable
    {
        $one = "'ALTER TABLE b FORCE'";
        $missing = "FakePdo::error('42S02', 1146)";
        $nothing = ", step 1 of what undoes it: It failed, and nothing was undone.\n\n  ALTER TABLE b FORCE";
        $again = "type this again:\n\n  bin/migrations down --connection=test --batch --config=migrations.php";
        $resolve = "This shows what ran of it, and how to settle it:\n\n  bin/migrations resolve --connection=test --config=migrations.php";

        yield 'nothing' => [$one, "'ALTER TABLE b' => {$missing}, ", $nothing, "When it is corrected, {$again}\n\nWhat ran was recorded when the migration was applied. After you write or correct its down(), this records that one:\n\n  bin/migrations resolve --connection=test --config=migrations.php '--applied=my blog/20260101000000'", ExitCode::Failed];

        yield 'nothing, since another session had a lock' => [$one, "'ALTER TABLE b' => FakePdo::error('HY000', 1205), ", $nothing, "Another session has a lock that it needs. When that one ends, {$again}", ExitCode::Busy];

        yield 'a part' => ["'SELECT 1', {$one}", "'ALTER TABLE b' => {$missing}, ", ", step 1 of what undoes it: It failed, and a part of the migration is there, or can be. Before this statement, 1 of 2 ran. Until someone settles it with resolve, no migration runs.\n\n  ALTER TABLE b FORCE", $resolve, ExitCode::Failed];

        yield 'nothing, as its row could not be written' => [$one, "'INSERT INTO `app`.`migrations_history`' => {$missing}, ", ': Nothing of it ran, since the history could not be written.', "This says what the history has of it:\n\n  bin/migrations status --connection=test --config=migrations.php", ExitCode::Failed];
    }

    /** Its file gives what undoes all of it, so that is not what to record. */
    public function testDownSaysHowElseToSettleOneThatStoppedWhenItFails(): void
    {
        $this->folder->mkdir('migrations');
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_a.php', down: "yield new RawSql('ALTER TABLE b FORCE');"), ['state' => 'stopped', 'flags' => '["between steps"]']);
        $again = "type this again:\n\n  bin/migrations down --connection=test --batch\n";

        $end = function (string $error) use ($ran): array {
            $this->connections(['test' => self::database([$ran], more: "'ALTER TABLE b' => {$error}, " . self::RUN)], '->development("production")');
            [$code, , $err] = $this->type('down', '--connection=test', '--batch');

            return [$code, explode("\n\nIt failed.\n\n", $err)[1] ?? $err];
        };

        $this->assertSame([ExitCode::Failed, "When it is corrected, {$again}\nWhat ran was recorded when the migration stopped. This shows it, and how to settle the migration by hand:\n\n  bin/migrations resolve --connection=test\n"], $end("FakePdo::error('42S02', 1146)"));
        $this->assertSame([ExitCode::Busy, "Another session has a lock that it needs. When that one ends, {$again}"], $end("FakePdo::error('HY000', 1205)"));
    }

    public function testStatusSaysWhereEachMigrationStands(): void
    {
        $ran = [
            self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php')),
            self::row($this->folder->migration("yield new RawSql('SELECT 2');", 'then/20260102000000_b.php')),
            self::row($this->folder->migration("yield new RawSql('SELECT 3');", 'migrations/20260103000000_c.php'), ['state' => 'failed', 'error_code' => '1050']),
        ];
        $bad = $this->folder->migration('yield 1;', 'migrations/20260104000000_d.php')->path;
        $this->connections(['default' => 'throw new LogicException()', 'test' => self::database($ran)]);

        $this->assertSame([ExitCode::Done, <<<TEXT
            db-1/app, production

            applied  2026-12-26 14:18 UTC  20260101000000_a
            missing  2026-12-26 14:18 UTC  20260102000000_b
            pending  2026-12-26 14:18 UTC  20260103000000_c (failed, with the error 1050)
            pending                        20260104000000_d

            warning: These ran, and have no file here:

              20260102000000_b

            Either this code is older than the database, or the files are gone, and a new database would not have what they did.

            error: {$bad}, step 1: A step is a builder of a statement, or a RawSql, and this is int.

            Migrations: 4. Pending: 2. Warnings: 1. Errors: 1.

            TEXT, ''], $this->type('status', '--connection=test'));
    }

    public function testStatusOfAProjectWithNoMigration(): void
    {
        $this->folder->mkdir('migrations');
        $this->connections(['default' => self::database([], self::IDLE)]);

        $this->assertSame([ExitCode::Done, <<<'TEXT'
            db-1/app, production. A run is going on, so this can change at any moment.

            Migrations: 0. Pending: 0. Warnings: 0. Errors: 0.

            TEXT, ''], $this->type('status', '--check'));
    }

    /**
     * @param array<string, string>                $files the body of each migration that is there
     * @param array<string, array{string, string}> $ran   the body and the state of each one that began
     */
    #[DataProvider('checks')]
    public function testStatusCheckEndsAsARunWould(array $files, array $ran, bool $isBusy, ExitCode $code): void
    {
        $this->folder->mkdir('migrations');
        $rows = [];

        foreach ($files as $name => $body) {
            $this->folder->migration($body, "migrations/2026010{$name}.php");
        }

        foreach ($ran as $name => [$body, $state]) {
            $rows[] = self::row($this->folder->migration($body, "then/2026010{$name}.php"), ['state' => $state]);
        }

        $this->connections(['default' => self::database($rows, $isBusy ? self::IDLE : '[]')]);

        [$ended, , $err] = $this->type('status', '--check');

        $this->assertSame([$code, $code === ExitCode::Busy ? "\nThis says when the run ends:\n\n  bin/migrations watch\n" : ''], [$ended, $err]);
        $this->assertSame([ExitCode::Done, ''], [$this->type('status')[0], $this->type('status')[2]]);
    }

    /** @return iterable<string, array{array<string, string>, array<string, array{string, string}>, bool, ExitCode}> */
    public static function checks(): iterable
    {
        [$a, $b, $c] = ["yield new RawSql('SELECT 1');", "yield new RawSql('SELECT 2');", "yield new RawSql('SELECT 3');"];
        [$first, $second] = ['1000000_a', '2000000_b'];

        yield 'all of it ran' => [[$first => $a], [$first => [$a, 'done']], false, ExitCode::Done];

        yield 'one is pending' => [[$first => $a, $second => $b], [$first => [$a, 'done']], false, ExitCode::Pending];

        yield 'one has no file' => [[$second => $b], [$first => [$a, 'done'], $second => [$b, 'done']], false, ExitCode::Done];

        yield 'one was edited' => [[$first => $c], [$first => [$a, 'done']], false, ExitCode::Failed];

        yield 'one was edited, and one is pending' => [[$first => $c, $second => $b], [$first => [$a, 'done']], false, ExitCode::Failed];

        yield 'one stopped halfway' => [[$first => $a], [$first => [$a, 'stopped']], false, ExitCode::Failed];

        yield 'a run is going on, with nothing left' => [[$first => $a], [$first => [$a, 'done']], true, ExitCode::Done];

        yield 'a run is going on, and one is pending' => [[$first => $a, $second => $b], [$first => [$a, 'done']], true, ExitCode::Busy];

        yield 'a run is at one' => [[$first => $a], [$first => [$a, 'running']], true, ExitCode::Busy];

        yield 'a run is at one of a newer version of the code' => [[$first => $a], [$first => [$a, 'done'], $second => [$b, 'running']], true, ExitCode::Done];

        yield 'a run is going on, and one was edited' => [[$first => $c], [$first => [$a, 'done']], true, ExitCode::Busy];
    }

    /**
     * @param array<string, int|string> $changes what the history has of it
     * @param null|string               $body    what its file has now, or null when it is gone
     * @param string                    $shown   what comes after its name
     */
    #[DataProvider('halfway')]
    public function testResolveShowsWhatCanBeLeftOfOneThatStopped(array $changes, ?string $body, string $shown, string $calls = ''): void
    {
        $file = $this->folder->migration(self::THREE, 'migrations/20260101000000_a.php');
        $row = self::row($file, $changes + ['state' => 'stopped', 'statements_total' => 3]);
        $body === null ? unlink($file->path) : $this->folder->migration($body, 'migrations/20260101000000_a.php');
        $this->connections(['default' => 'throw new LogicException()', 'the test' => self::database([$row])], $calls);

        $this->assertSame([ExitCode::Failed, "-- db-1/app, production\n\n-- 20260101000000_a stopped halfway: {$shown}", <<<'TEXT'
            When the database has all of it, such as after you finish it by hand:

              bin/migrations resolve '--connection=the test' --applied=20260101000000

            When it has nothing of it, such as after you undo it by hand:

              bin/migrations resolve '--connection=the test' --rolled-back=20260101000000

            TEXT], $this->type('resolve', '--connection=the test'));
    }

    /** @return iterable<string, array{0: array<string, int|string>, 1: ?string, 2: string, 3?: string}> */
    public static function halfway(): iterable
    {
        $failed = "it failed with the error 1072.\n\n-- This ran:\nSELECT 1;\n\n-- This failed, and can have left something:\nSELECT '\\u{1B}[2K';\n\n-- This did not run:\nSELECT 3;\n\n";
        $error = ['error_code' => '1072'];

        yield 'at a statement' => [$error, self::THREE, $failed];

        yield 'at the first, with no code of the server' => [['statements_done' => 0], self::THREE, "it failed.\n\n-- This failed, and can have left something:\nSELECT 1;\n\n-- This did not run:\nSELECT '\\u{1B}[2K';\nSELECT 3;\n\n"];

        yield 'at the last' => [['statements_done' => 2, 'error_code' => "10\n72"], self::THREE, "it failed with the error 10\\u{A}72.\n\n-- This ran:\nSELECT 1;\nSELECT '\\u{1B}[2K';\n\n-- This failed, and can have left something:\nSELECT 3;\n\n"];

        yield 'cut short' => [['state' => 'running'], self::THREE, "nothing says how it ended.\n\n-- This ran:\nSELECT 1;\n\n-- This can have run too, or a part of it:\nSELECT '\\u{1B}[2K';\n\n-- This did not run:\nSELECT 3;\n\n"];

        yield 'cut short at its end, or not' => [['state' => 'running', 'statements_done' => 3], self::THREE, "nothing says how it ended, or whether a run is at it still.\n\n-- This ran:\nSELECT 1;\nSELECT '\\u{1B}[2K';\nSELECT 3;\n\n", '->turnOffIn("production", Rule::OneRun)'];

        yield 'in a transaction' => [['flags' => '["NoDrop off","in a transaction"]'], self::THREE, "it failed.\n\n-- This was rolled back, but for rows in a table with no transactions:\nSELECT 1;\nSELECT '\\u{1B}[2K';\n\n-- This did not run:\nSELECT 3;\n\n"];

        yield 'at the end of a transaction' => [['statements_done' => 3, 'flags' => '["in a transaction"]'], self::THREE, "it failed.\n\n-- This was rolled back, but for rows in a table with no transactions:\nSELECT 1;\nSELECT '\\u{1B}[2K';\nSELECT 3;\n\n"];

        $between = $error + ['flags' => '["between steps"]'];
        $clean = "it failed with the error 1072.\n\n-- This ran:\nSELECT 1;\n\n-- This failed, and left nothing:\nSELECT '\\u{1B}[2K';\n\n-- This did not run:\nSELECT 3;\n\n";

        yield 'between two steps' => [$between + ['down_sql' => '{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"SELECT 5","parameters":[]}],[{"sql":"SELECT 4","parameters":[]}]]}'], self::THREE, "{$clean}-- This undoes what ran, and can erase data:\nSELECT 5;\nSELECT 4;\n\n"];

        yield 'between two steps, where nothing is erased, with its file corrected' => [
            $between + ['down_sql' => '{"format":1,"transaction":false,"erases":false,"steps":[[{"sql":"SELECT 4","parameters":[]}]]}'],
            "yield new RawSql(['SELECT 1', 'SELECT 2', 'SELECT 3']);",
            "{$clean}-- This undoes what ran:\nSELECT 4;\n\n-- Its file does not give this any more:\nSELECT '\\u{1B}[2K';\n\n-- Its file gives this now:\nSELECT 2;\n\n",
        ];

        yield 'with its file gone' => [$error, null, $failed];

        yield 'with its file corrected' => [$error, "yield new RawSql(['SELECT 1', 'SELECT 2', 'SELECT 3']);", "{$failed}-- Its file does not give this any more:\nSELECT '\\u{1B}[2K';\n\n-- Its file gives this now:\nSELECT 2;\n\n"];

        yield 'with a file that has more now' => [$error, self::THREE . " yield new RawSql('SELECT 4');", "{$failed}-- Its file gives this now:\nSELECT 4;\n\n"];

        yield 'with a file that gives nothing' => [$error, 'yield 1;', "{$failed}-- Its file gives no SQL now, and lint says why.\n\n"];
    }

    /** Then what has to be done by hand is the other way around. */
    public function testResolveShowsWhatCanBeLeftOfOneThatStoppedWhileItWasUndone(): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php', down: self::THREE);
        $row = self::row($file, ['direction' => 'down', 'state' => 'stopped', 'statements_total' => 3, 'error_code' => '1451']);
        // What its file gives to apply it is of the other direction, and is told apart all the same.
        $this->folder->migration("yield new RawSql('SELECT 4');", 'migrations/20260101000000_a.php', down: self::THREE);
        $this->connections(['default' => self::database([$row])]);
        $left = "-- 20260101000000_a stopped halfway, while it was undone: it failed with the error 1451.\n\n-- This ran:\nSELECT 1;\n\n-- This failed, and can have left something:\nSELECT '\\u{1B}[2K';\n\n-- This did not run:\nSELECT 3;\n\n-- Its file does not give this any more:\nSELECT 1;\n\n-- Its file gives this now:\nSELECT 4;\n\n";

        $this->assertSame([ExitCode::Failed, "-- db-1/app, production\n\n{$left}", <<<'TEXT'
            When the database has all of it, such as after you make again by hand what went:

              bin/migrations resolve --applied=20260101000000

            When it has nothing of it, such as after you undo the rest by hand:

              bin/migrations resolve --rolled-back=20260101000000

            TEXT], $this->type('resolve'));

        $this->read = static fn (): string => 'no';
        $this->assertStringStartsWith("{$left}After this, the next run applies all of it again, from the first statement. ", $this->type('resolve', '--rolled-back=20260101000000')[2]);
    }

    /**
     * @param array<string, int|string> $changes what the history has of it
     * @param string                    $shown   what comes after its name
     * @param bool                      $isDown  whether `down` undoes what is there of it
     */
    #[DataProvider('partial')]
    public function testInDevelopmentResolveShowsDownToo(array $changes, string $shown, bool $isDown, string $nothing): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1'); yield new RawSql('SELECT 2');", 'migrations/20260101000000_a.php', down: "yield new RawSql(['SELECT 3', 'SELECT 4']);");
        $row = self::row($file, $changes + ['statements_total' => 2, 'flags' => '["between steps"]']);
        $this->connections(['test' => self::database([$row])], '->development("production")');
        $down = $isDown ? "To undo what is there of it:\n\n  bin/migrations down --connection=test\n\n" : '';

        $this->assertSame([ExitCode::Failed, "-- db-1/app, production\n\n-- 20260101000000_a stopped halfway{$shown}\n\n", <<<TEXT
            {$down}When the database has all of it, such as after you finish it by hand:

              bin/migrations resolve --connection=test --applied=20260101000000

            When it has nothing of it, such as after you undo {$nothing} by hand:

              bin/migrations resolve --connection=test --rolled-back=20260101000000

            TEXT], $this->type('resolve', '--connection=test'));
    }

    /** @return iterable<string, array{array<string, int|string>, string, bool, string}> */
    public static function partial(): iterable
    {
        yield 'it stopped' => [['state' => 'stopped'], ": it failed.\n\n-- This ran:\nSELECT 1;\n\n-- This failed, and left nothing:\nSELECT 2;\n\n-- This undoes what ran, and can erase data:\nSELECT 3;\nSELECT 4;", true, 'it'];

        // What undoes it is what failed, so it is there once.
        yield 'nothing of that was undone' => [['direction' => 'down', 'state' => 'failed', 'statements_done' => 0], ", while it was undone: it failed.\n\n-- This failed, and left nothing:\nSELECT 3;\n\n-- This did not run:\nSELECT 4;", true, 'the rest'];

        yield 'a part of that was undone' => [['direction' => 'down', 'state' => 'stopped'], ", while it was undone: it failed.\n\n-- This ran:\nSELECT 3;\n\n-- This failed, and can have left something:\nSELECT 4;", false, 'the rest'];
    }

    public function testResolveShowsEachOneThatStoppedAndNoOther(): void
    {
        $first = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'then/20260101000000_a.php'), ['id' => 2, 'module' => 'my blog', 'state' => 'stopped', 'statements_done' => 0]);
        $second = self::row($this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260102000000_b.php'), ['id' => 3, 'state' => 'running', 'statements_done' => 0]);
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 3');", 'migrations/20251231000000_c.php'));
        $this->folder->migration("yield new RawSql('SELECT 4');", 'migrations/20260104000000_d.php');
        $this->connections(['test' => self::database([$first, $second, $ran])]);

        $this->assertSame([ExitCode::Failed, <<<'TEXT'
            -- db-1/app, production

            -- my blog/20260101000000_a stopped halfway: it failed.

            -- This failed, and can have left something:
            SELECT 1;

            -- 20260102000000_b stopped halfway: nothing says how it ended.

            -- This can have run too, or a part of it:
            SELECT 2;


            TEXT, <<<'TEXT'
            When the database has all of it, such as after you finish it by hand:

              bin/migrations resolve --config=migrations.php --connection=test '--applied=my blog/20260101000000'

            When it has nothing of it, such as after you undo it by hand:

              bin/migrations resolve --config=migrations.php --connection=test '--rolled-back=my blog/20260101000000'

            When the database has all of it, such as after you finish it by hand:

              bin/migrations resolve --config=migrations.php --connection=test --applied=20260102000000

            When it has nothing of it, such as after you undo it by hand:

              bin/migrations resolve --config=migrations.php --connection=test --rolled-back=20260102000000

            TEXT], $this->type('resolve', '--config=migrations.php', '--connection=test'));
    }

    public function testResolveWithNothingToSettle(): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'));
        $this->connections(['default' => self::database([$ran]), 'test' => self::database([['state' => 'running'] + $ran], self::IDLE)]);

        $this->assertSame([ExitCode::Done, "-- db-1/app, production\n\n-- Nothing stopped halfway.\n", ''], $this->type('resolve'));
        $this->assertSame([
            ExitCode::Busy,
            "-- db-1/app, production. A run is going on, so this can change at any moment.\n\n-- Nothing stopped halfway.\n",
            "\nThis says when the run ends:\n\n  bin/migrations watch --connection=test\n",
        ], $this->type('resolve', '--connection=test'));
    }

    /**
     * @param null|string $state where the history has it, or null when it never ran
     * @param string      $asked what a person reads before the question, and the question
     */
    #[DataProvider('questions')]
    public function testInProductionAPersonSaysWhatIsRecorded(?string $state, bool $hasFile, string $typed, string $asked, string $recorded, string $calls = ''): void
    {
        $file = $this->folder->migration("yield new RawSql(['SELECT 1', 'SELECT 2']);", 'modules/blog/20260101000000_a.php');
        $other = self::row($this->folder->migration("yield new RawSql('SELECT 3');", 'modules/blog/20260102000000_b.php'), ['id' => 2, 'module' => 'blog']);
        $row = self::row($file, ['module' => 'blog', 'state' => (string) $state]);
        $hasFile || unlink($file->path);
        $database = self::database($state === null ? [$other] : [$row, $other], more: self::RUN);
        $this->connections(['default' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', $database)], $calls, 'modules/*');

        $this->read = static fn (): string => "no\n";
        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", "{$asked} Type yes: \nNobody said yes, so nothing was recorded.\n"], $this->type('resolve', $typed));
        $this->assertSame([], self::added());

        $this->read = static fn (): string => " Yes\n";
        $this->assertSame([ExitCode::Done, "db-1/app, production\n\nRecorded: the database {$recorded} blog/20260101000000_a. None of its SQL ran.\n", "{$asked} Type yes: \n"], $this->type('resolve', $typed));
        $this->assertSame([['blog', '20260101000000', 'a', $recorded === 'has' ? 'up' : 'down']], self::added());
    }

    /** @return iterable<string, array{0: ?string, 1: bool, 2: string, 3: string, 4: string, 5?: string}> */
    public static function questions(): iterable
    {
        [$applied, $undone] = ['--applied=blog/20260101000000', '--rolled-back=20260101000000'];
        $left = "-- blog/20260101000000_a stopped halfway: it failed.\n\n-- This ran:\nSELECT 1;\n\n-- This failed, and can have left something:\nSELECT 2;\n\n";
        $sql = "-- This is its SQL:\nSELECT 1;\nSELECT 2;\n\n";
        $here = 'Record that db-1/app, production, has';

        yield 'finished by hand' => ['stopped', true, $applied, "{$left}After this, no run applies it. {$here} all that its file gives now?", 'has'];

        yield 'undone by hand' => ['stopped', true, $undone, "{$left}After this, the next run applies all of it again, from the first statement. {$here} nothing of it?", 'does not have'];

        yield 'finished by hand, with its file gone' => ['stopped', false, $applied, "{$left}After this, no run applies it. {$here} all of it?", 'has'];

        yield 'undone by hand, with its file gone' => ['stopped', false, $undone, "{$left}It has no file here, so no run applies it again. {$here} nothing of it?", 'does not have'];

        yield 'nobody can tell' => ['running', true, $undone, "-- blog/20260101000000_a stopped halfway: nothing says how it ended, or whether a run is at it still.\n\n-- This ran:\nSELECT 1;\n\n-- This can have run too, or a part of it:\nSELECT 2;\n\nAfter this, the next run applies all of it again, from the first statement. {$here} nothing of it?", 'does not have', '->turnOffIn("production", Rule::OneRun)'];

        yield 'made by hand' => [null, true, $applied, "-- blog/20260101000000_a is not applied.\n\n{$sql}After this, no run applies it. {$here} all that its file gives now?", 'has'];

        yield 'not there any more' => ['done', true, $undone, "-- blog/20260101000000_a is applied.\n\n{$sql}After this, the next run applies all of it again, from the first statement. {$here} nothing of it?", 'does not have'];
    }

    /**
     * @param null|string $then  the body of its `down()` when it was applied, or null for none
     * @param null|string $now   the same, for its file now
     * @param string      $shown what a person reads before the question
     */
    #[DataProvider('undoings')]
    public function testInProductionAPersonSeesWhatUndidItAndWhatDoesNow(?string $then, ?string $now, string $shown): void
    {
        $body = "yield new RawSql('SELECT 1');";
        $ran = self::row($this->folder->migration($body, 'migrations/20260101000000_a.php', down: $then));
        $this->folder->migration($body, 'migrations/20260101000000_a.php', down: $now);
        $this->connections(['default' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database([$ran], more: self::RUN))]);
        $asked = "-- 20260101000000_a is applied, and its file gives something else to undo it now.\n\n{$shown}Record what its file gives now, in db-1/app, production? Type yes: \n";

        $this->read = static fn (): string => "no\n";
        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", "{$asked}Nobody said yes, so nothing was recorded.\n"], $this->type('resolve', '--applied=20260101000000'));
        $this->assertSame([], self::added());

        $this->read = static fn (): string => "yes\n";
        $this->assertSame([ExitCode::Done, "db-1/app, production\n\nRecorded: what undoes 20260101000000_a. None of its SQL ran.\n", $asked], $this->type('resolve', '--applied=20260101000000'));
        $this->assertSame([[null, '20260101000000', 'a', 'up']], self::added());
    }

    /** @return iterable<string, array{null|string, null|string, string}> */
    public static function undoings(): iterable
    {
        yield 'nothing did' => [null, "yield new RawSql(['SELECT 2', \"SELECT '\\x1B[2K'\"]);", "-- Recorded: nothing undoes it.\n\n-- By its file now: this undoes it, outside a transaction, and can erase data.\nSELECT 2;\nSELECT '\\u{1B}[2K';\n\n"];

        yield 'nothing does now' => ["yield Table::alter('a')->dropIndex('b');", null, "-- Recorded: this undoes it, outside a transaction.\nALTER TABLE `a` DROP INDEX `b`;\n\n-- By its file now: nothing undoes it.\n\n"];

        yield 'there is nothing to undo now' => ["yield Update::create()->table('a')->set('b', 1);", 'return [];', "-- Recorded: this undoes it, in a transaction, and can erase data.\nUPDATE `a` SET `b` = 1;\n\n-- By its file now: there is nothing to undo.\n\n"];
    }

    public function testInDevelopmentWhatUndoesItIsRecordedAtOnce(): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'));
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php', down: 'return [];');
        $this->connections(['default' => self::database([$ran], more: self::RUN)], '->development("production")');

        $this->assertSame([ExitCode::Done, "db-1/app, production\n\nRecorded: what undoes 20260101000000_a. None of its SQL ran.\n", ''], $this->type('resolve', '--applied=20260101000000'));
    }

    public function testWithNoTerminalNobodySaysWhatProductionHas(): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'));
        $this->connections(['default' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database([$ran], more: self::RUN))]);

        $this->assertSame([
            ExitCode::Failed,
            "db-1/app, production\n\n",
            "The policy file does not say that production is for development, so a person has to say this at a terminal, and there is none here. Nothing was recorded.\n",
        ], $this->type('resolve', '--rolled-back=20260101000000'));
        $this->assertSame([], self::added());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testInDevelopmentNobodyIsAsked(bool $hasTerminal): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        // Another session had a lock on the history the first time.
        $locked = "'INSERT INTO `app`.`migrations_history`' => FakePdo::series(FakePdo::error('HY000', 1205), 1), 'SHOW WARNINGS' => [], ";
        $this->connections(['default' => str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database([], more: self::RUN . $locked))], '->development("production")');
        $this->read = $hasTerminal ? static fn (): never => throw new LogicException('It asked.') : null;

        $this->assertSame([ExitCode::Done, <<<'TEXT'
            db-1/app, production

            Another session has a lock that it needs, so it gave up. It tries again in 1 s.
            Recorded: the database has 20260101000000_a. None of its SQL ran.

            TEXT, ''], $this->type('resolve', '--applied=20260101000000'));
        $this->assertSame([1000000], $this->pauses);
        $this->assertCount(2, self::added());
    }

    #[TestWith(['resolve', '--applied=20260101000000'])]
    #[TestWith(['resolve', '--rolled-back=20260102000000'])]
    #[TestWith(['baseline', '--to=20260101000000'])]
    public function testWhatTheHistorySaysAlreadyIsNoQuestion(string $verb, string $typed): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'));
        $this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260102000000_b.php');
        $this->connections(['default' => self::database([$ran])]);
        $this->read = static fn (): never => throw new LogicException('It asked.');

        $this->assertSame([ExitCode::Done, "db-1/app, production\n\nThe history says that already, so there is nothing to record.\n", ''], $this->type($verb, $typed));
    }

    #[TestWith(['resolve', '--applied=20260101000000'])]
    #[TestWith(['baseline', '--to=20260101000000'])]
    public function testWhatChangedWhileAPersonReadIsShownAgain(string $verb, string $typed): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->connections(['default' => self::database([], more: self::RUN)]);
        $this->read = function (): string {
            $this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260101000000_a.php');

            return 'yes';
        };

        [$code, $out, $err] = $this->type($verb, $typed);

        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n"], [$code, $out]);
        $this->assertStringEndsWith("Type yes: \nWhat was shown is not so any more, so nothing was recorded. Someone else settled it, a run was at it, or a file changed.\n\nThis shows what there is now, and asks again:\n\n  bin/migrations {$verb} {$typed}\n", $err);
    }

    #[TestWith(['resolve', '--applied=20260101000000'])]
    #[TestWith(['baseline', '--to=none'])]
    public function testNothingIsRecordedWhileARunIsGoingOn(string $verb, string $typed): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->connections(['test' => self::database([], self::IDLE)]);

        $this->assertSame([ExitCode::Busy, "db-1/app, production\n\n", <<<'TEXT'
            Another run is going on in db-1/app, so nothing was recorded. It is of deployer, in session 61.

            This says when the run ends:

              bin/migrations watch --connection=test

            TEXT], $this->type($verb, '--connection=test', $typed));
    }

    #[TestWith(['', '--applied and --rolled-back say the opposite of each other, so it takes one of them.', '--applied=20260101000000', '--rolled-back=20260101000000'])]
    #[TestWith(['', "A version is a UTC time in 14 digits, such as 20261216143000; '20260101000000_a' is not.", '--applied=20260101000000_a'])]
    #[TestWith(['', "A version is a UTC time in 14 digits, such as 20261216143000; 'b/20260101000000' is not.", '--rolled-back=a/b/20260101000000'])]
    #[TestWith(["db-1/app, production\n\n", 'There is no migration blog/20260101000000, in the folders or in the history.', '--applied=blog/20260101000000'])]
    public function testResolveSaysWhatItCannotTake(string $out, string $message, string ...$typed): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->connections(['default' => $out === '' ? 'throw new LogicException("It connected.")' : self::database([])]);

        $this->assertSame([ExitCode::Usage, $out, <<<TEXT
            {$message}

              bin/migrations resolve [--connection=<name>] [--applied=<version>] [--rolled-back=<version>] [-v] [--config=<file>]

            TEXT], $this->type('resolve', ...$typed));
    }

    /**
     * @param string             $lists what a person reads before the question
     * @param list<list<string>> $added what is recorded after a yes
     */
    #[DataProvider('baselines')]
    public function testOfAnOlderDatabaseAPersonSaysWhatItHas(string $to, string $lists, string $share, array $added): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'modules/blog/20260101000000_a.php');
        $this->folder->migration("yield new RawSql('SELECT 2');", 'modules/shop/20260102000000_b.php');
        $database = str_replace('new FakePdo(', '$GLOBALS["server"] = new FakePdo(', self::database([], more: self::RUN . "'SELECT EXISTS' => 1, "));
        $this->connections(['default' => $database], folder: 'modules/*');
        $said = "db-1/app, production\n\n";
        $asked = "{$lists}Record that db-1/app, production, has {$share} migrations? Type yes: \n";
        $recorded = "Recorded: the database has {$share} migrations. None of their SQL ran.\n";

        $this->assertSame([ExitCode::Failed, $said, "The policy file does not say that production is for development, so a person has to say this at a terminal, and there is none here. Nothing was recorded.\n"], $this->type('baseline', $to));
        $this->assertSame([], self::added());

        $this->read = static fn (): string => 'no';
        $this->assertSame([ExitCode::Failed, $said, "{$asked}Nobody said yes, so nothing was recorded.\n"], $this->type('baseline', $to));
        $this->assertSame([], self::added());

        $this->read = static fn (): string => 'yes';
        $this->assertSame([ExitCode::Done, "{$said}{$recorded}", $asked], $this->type('baseline', $to));
        $this->assertSame($added, self::added());

        $this->read = static fn (): never => throw new LogicException('It asked.');
        $this->connections(['default' => $database], '->development("production")', 'modules/*');
        $this->assertSame([ExitCode::Done, "{$said}{$lists}{$recorded}", ''], $this->type('baseline', $to));
        $this->assertSame($added, self::added());
    }

    /** @return iterable<string, array{string, string, string, list<list<string>>}> */
    public static function baselines(): iterable
    {
        $has = "The database has these, and no run applies them:\n\n";
        $lacks = "The database does not have these, and the next run applies them:\n\n";
        [$first, $second] = ["  blog/20260101000000_a\n", "  shop/20260102000000_b\n"];
        $rows = [['blog', '20260101000000', 'a', 'up'], ['shop', '20260102000000', 'b', 'up']];

        yield 'the first' => ['--to=20260101000000', "{$has}{$first}\n{$lacks}{$second}\n", '1 of 2', [$rows[0]]];

        yield 'both' => ['--to=20260102000000', "{$has}{$first}{$second}\n", '2 of 2', $rows];

        yield 'none' => ['--to=none', "{$lacks}{$first}{$second}\n", '0 of 2', [['blog', '20260101000000', 'a', 'down'], ['shop', '20260102000000', 'b', 'down']]];
    }

    #[TestWith(['', 'baseline needs --to=, with the version of the last migration that the database has, or none.'])]
    #[TestWith(['', "A version is a UTC time in 14 digits, such as 20261216143000; 'blog/20260101000000' is not.", '--to=blog/20260101000000'])]
    #[TestWith(["db-1/app, production\n\n", 'There is no migration 20260102000000 in the folders.', '--to=20260102000000'])]
    public function testBaselineSaysWhatItCannotTake(string $out, string $message, string ...$typed): void
    {
        $this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php');
        $this->connections(['default' => $out === '' ? 'throw new LogicException("It connected.")' : self::database([])]);

        $this->assertSame([ExitCode::Usage, $out, <<<TEXT
            {$message}

              bin/migrations baseline [--connection=<name>] --to=<version|none> [-v] [--config=<file>]

            TEXT], $this->type('baseline', ...$typed));
    }

    public function testBaselineAfterOneRanIsRefused(): void
    {
        $this->connections(['default' => self::database([self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'))])]);

        $this->assertSame([ExitCode::Failed, "db-1/app, production\n\n", <<<'TEXT'
            The history says already that the database has 20260101000000_a, and baseline is only for one that says nothing. resolve takes each migration by itself, with --applied= or --rolled-back=.

            When it is corrected, type this again:

              bin/migrations baseline --to=none

            TEXT], $this->type('baseline', '--to=none'));
    }

    /** With nothing else typed, it says what to type, and writes nothing. */
    public function testAcceptShowsWhatNoEditChanged(): void
    {
        [$first, $second] = [$this->changed('20260101000000_a'), $this->changed('20260102000000_b', release: RecordedSql::release())];
        $rows = [...$this->others(), $first, $second, $this->changed('20260103000000_c', release: null)];
        $this->connections(['the test' => self::database($rows)], '->development("production")');
        $installed = RecordedSql::release();
        $differ = static fn (string $name, string $why): string => <<<TEXT
            {$name}.php gives other SQL than what ran. It was not edited since, and rak200/sql-builder {$why}

            Where they differ, this ran:

            SELECT "{$name}" NULL;

            Where they differ, it gives this now:

            SELECT "{$name}";


            TEXT;

        [$code, $out, $err] = $this->type('accept', '--connection=the test', '-v');

        $this->assertSame([ExitCode::Failed, <<<'TEXT'

            If the new SQL does the same to a database as what ran, this accepts it for every one:

              bin/migrations accept --all '--connection=the test' -v
              bin/migrations accept 20260102000000 '--connection=the test' -v

            TEXT], [$code, $err]);
        $this->assertSame(
            "db-1/app, production\n\n"
            . $differ('20260101000000_a', "went from 0.20.0 to {$installed}.")
            . $differ('20260102000000_b', "is still {$installed}: the policy file, or something else that it uses, changed that.")
            . $differ('20260103000000_c', "went from an unknown release to {$installed}.")
            . "To accept: 3. Warnings: 0. Errors: 0.\n",
            str_replace("{$this->folder->path}/migrations/", '', $out)
        );
        $this->assertFileDoesNotExist('migrations.accepted.json');
    }

    public function testAcceptAllTakesWhatRanWithTheSqlOfAnotherRelease(): void
    {
        $rows = [$this->changed('20260101000000_a'), $this->changed('20260102000000_b', release: null), ...$this->others()];
        $this->connections(['default' => self::database($rows)], '->development("production")');

        [$code, $out, $err] = $this->type('accept', '--all');

        $path = "{$this->folder->path}/migrations.accepted.json";
        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertStringContainsString("SELECT \"20260101000000_a\" NULL;\n", $out);
        $this->assertStringContainsString("SELECT \"20260102000000_b\" NULL;\n", $out);
        $this->assertStringEndsWith("\n\nAccepted: 2. Warnings: 0. Errors: 0.\n\nThis file says so, and goes with the code to every database:\n\n  {$path}\n", $out);
        $this->assertSame(['20260101000000_a', '20260102000000_b'], self::accepted($path));

        $this->assertSame([ExitCode::Done, "db-1/app, production\n\nAccepted: 0. Warnings: 0. Errors: 0.\n", ''], $this->type('accept', '--all'));
        $this->assertSame([ExitCode::Done, "db-1/app, production\n\nTo accept: 0. Warnings: 0. Errors: 0.\n", ''], $this->type('accept'));
        $this->assertStringContainsString("  20260101000000_a (other SQL now, accepted)\n", $this->type('status')[1]);
    }

    public function testARunGoesOnWithWhatIsAccepted(): void
    {
        $row = $this->changed('20260101000000_a');
        $this->folder->migration("yield new RawSql('SELECT 2');", 'migrations/20260102000000_b.php');
        $this->connections(['default' => self::database([$row], more: self::RUN)], '->development("production")');
        $this->assertSame([ExitCode::Failed, ExitCode::Failed], [$this->type('status', '--check')[0], $this->type('migrate')[0]]);

        $this->assertSame(ExitCode::Done, $this->type('accept', '--all')[0]);

        $this->assertSame(ExitCode::Pending, $this->type('status', '--check')[0]);
        [$code, $out] = $this->type('migrate');
        $this->assertSame(ExitCode::Done, $code);
        $this->assertStringEndsWith("\n\nApplied: 1.\n", $out);
    }

    /** It takes the others all the same, and does not end as when there is nothing left. */
    public function testAcceptAllLeavesWhatAnotherReleaseIsNoReasonFor(): void
    {
        $edited = ['file_checksum' => 'of then'] + $this->changed('20260104000000_d');
        $wrong = $this->changed('20260105000000_e', now: 'yield 1;');
        $this->connections(['default' => self::database([$this->changed('20260101000000_a'), $this->changed('blog/20260102000000_b', release: RecordedSql::release()), $edited, $wrong])], '->development("production")->folders("modules/*")');

        [$code, $out, $err] = $this->type('accept', '--all');

        $this->assertSame([ExitCode::Failed, ''], [$code, $err]);
        $this->assertStringContainsString("\n\nerror: {$this->folder->path}/modules/blog/20260102000000_b.php gives other SQL than what ran. It was not edited since, ", $out);
        $this->assertStringContainsString("\n\nUndo what changed it. Or, if both do the same to a database, type accept blog/20260102000000 in development, and deploy the file that it writes.\n\n", $out);
        $this->assertStringContainsString("\n\nerror: {$this->folder->path}/migrations/20260104000000_d.php gives other SQL than what ran. It was edited since, ", $out);
        $this->assertStringContainsString("\n\nerror: {$this->folder->path}/migrations/20260105000000_e.php ran, and cannot be rendered now. ", $out);
        $this->assertStringContainsString("\n\nAccepted: 1. Warnings: 0. Errors: 3.\n\nThis file says so, ", $out);
        $this->assertSame(['20260101000000_a'], self::accepted('migrations.accepted.json'));

        $this->assertSame(ExitCode::Done, $this->type('accept', 'blog/20260102000000')[0], 'By its version, it takes it.');
        $this->assertSame(['20260101000000_a', 'blog/20260102000000_b'], self::accepted('migrations.accepted.json'));

        [$code, $out] = $this->type('accept', '20260104000000');

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringEndsWith(" If the edit changes no SQL, such as a comment, undo it, type accept, and make it again.\n\nAccepted: 0. Warnings: 0. Errors: 1.\n", $out);
    }

    /** @param list<string> $names the ones that it takes */
    #[TestWith(['20260101000000', ['20260101000000_a', 'blog/20260101000000_a']])]
    #[TestWith(['blog/20260101000000', ['blog/20260101000000_a']])]
    public function testAcceptTakesTheOnesWithAVersionAlone(string $typed, array $names): void
    {
        $rows = [$this->changed('20260101000000_a'), $this->changed('blog/20260101000000_a'), $this->changed('20260102000000_b')];
        $this->connections(['default' => self::database($rows)], '->development("production")->folders("modules/*")');

        [$code, $out, $err] = $this->type('accept', $typed);

        $this->assertSame([ExitCode::Done, ''], [$code, $err]);
        $this->assertStringContainsString('Accepted: ' . count($names) . '. Warnings: 0. Errors: 0.', $out);
        $this->assertStringNotContainsString('20260102000000_b', $out);
        $this->assertSame($names, self::accepted('migrations.accepted.json'));
    }

    #[TestWith([])]
    #[TestWith(['--all'])]
    #[TestWith(['20260101000000'])]
    public function testInProductionAcceptOnlyShows(string ...$typed): void
    {
        $this->connections(['default' => self::database([$this->changed('20260101000000_a')])]);

        [$code, $out, $err] = $this->type('accept', ...$typed);

        $this->assertSame([ExitCode::Failed, <<<TEXT

            The policy file does not say that production is for development, so nothing is accepted from here. Type accept in development, on a database that has the SQL that ran, and deploy the file that it writes:

              {$this->folder->path}/migrations.accepted.json

            TEXT], [$code, $err]);
        $this->assertStringStartsWith("db-1/app, production\n\n{$this->folder->path}/migrations/20260101000000_a.php gives other SQL than what ran. ", $out);
        $this->assertStringEndsWith("\n\nTo accept: 1. Warnings: 0. Errors: 0.\n", $out);
        $this->assertFileDoesNotExist('migrations.accepted.json');
    }

    /**
     * As a database that was built after the new release does, where another one can have what does not go on.
     *
     * @param list<array<string, null|int|string>> $rows
     */
    #[DataProvider('silent')]
    public function testWhereNoOtherReleaseWroteWhatRanAcceptSaysSo(array $rows, string $count, string ...$typed): void
    {
        $this->folder->migration("yield new RawSql('SELECT \"20260101000000_a\"');", 'migrations/20260101000000_a.php');
        $this->connections(['default' => self::database($rows, self::IDLE)], '->development("production")');

        $release = RecordedSql::release();
        $this->assertSame([ExitCode::Done, <<<TEXT
            db-1/app, production. A run is going on, so this can change at any moment.

            warning: No other release of rak200/sql-builder than {$release}, which is installed, wrote what ran here. So this says nothing of a database that has the SQL of another.

            {$count}: 0. Warnings: 1. Errors: 0.

            TEXT, ''], $this->type('accept', ...$typed));
        $this->assertFileDoesNotExist('migrations.accepted.json');
    }

    /** @return iterable<string, array{0: list<array<string, null|int|string>>, 1: string, 2?: string}> */
    public static function silent(): iterable
    {
        $folder = new TemporaryFolder();
        $ran = self::row($folder->migration("yield new RawSql('SELECT \"20260101000000_a\"');", '20260101000000_a.php'));
        $folder->remove();

        yield 'nothing ran' => [[], 'To accept'];

        yield 'this release wrote it' => [[$ran], 'To accept'];

        yield 'with --all' => [[$ran], 'Accepted', '--all'];

        yield 'another one wrote what left nothing' => [[['state' => 'failed', 'sql_builder_version' => '0.20.0'] + $ran], 'To accept'];
    }

    /** What counts there is that database alone, and a pipeline can ask at every deploy. */
    #[TestWith(['accept'])]
    #[TestWith(['accept', '--all'])]
    public function testInProductionAcceptSaysNothingOfOtherDatabases(string ...$typed): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT \"20260101000000_a\"');", 'migrations/20260101000000_a.php'));
        $this->connections(['default' => self::database([$ran])]);

        $this->assertSame([ExitCode::Done, "db-1/app, production\n\nTo accept: 0. Warnings: 0. Errors: 0.\n", ''], $this->type(...$typed));
    }

    /**
     * Something is left here, and that is enough to say.
     *
     * @param array<string, string> $changes
     */
    #[TestWith(['To accept: 1. Warnings: 0. Errors: 0.', []])]
    #[TestWith(['To accept: 0. Warnings: 0. Errors: 1.', ['file_checksum' => 'of then']])]
    public function testWhereSomethingDiffersThereIsNoWarningOfOtherDatabases(string $count, array $changes): void
    {
        $this->connections(['default' => self::database([$changes + $this->changed('20260101000000_a', release: RecordedSql::release())])], '->development("production")');

        [$code, $out] = $this->type('accept');

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringContainsString("\n\n{$count}\n", $out);
    }

    /** @param string $line where it stands */
    #[TestWith(['20251231000000', 'applied  2026-12-26 14:18 UTC  20251231000000_other'])]
    #[TestWith(['20260201000000', 'pending                        20260201000000_pending'])]
    #[TestWith(['20260202000000', 'stopped  2026-12-26 14:18 UTC  20260202000000_stopped'])]
    public function testOfOneWithNothingToAcceptItSaysWhereItStands(string $typed, string $line): void
    {
        $this->connections(['default' => self::database([$this->changed('20260101000000_a'), ...$this->others()])], '->development("production")');

        $this->assertSame([ExitCode::Done, "db-1/app, production\n\n{$line}\n\nAccepted: 0. Warnings: 0. Errors: 0.\n", ''], $this->type('accept', $typed));
    }

    public function testAcceptOfWhatDoesNotGiveTheSameSqlTwiceEndsWithTheSameCommand(): void
    {
        $row = $this->changed('20260101000000_a', now: "yield new RawSql('SELECT \"' . uniqid(more_entropy: true) . '\"');");
        $this->connections(['default' => self::database([$row])], '->development("production")');

        [$code, , $err] = $this->type('accept', '--config=migrations.php', '20260101000000');

        $this->assertSame([ExitCode::Failed, <<<TEXT
            {$this->folder->path}/migrations/20260101000000_a.php did not give the same SQL twice, so nothing was accepted. Where it has a random value, write in its place the one that ran.

            When it is corrected, type this again:

              bin/migrations accept 20260101000000 --config=migrations.php

            TEXT], [$code, $err]);
        $this->assertFileDoesNotExist('migrations.accepted.json');
    }

    #[TestWith([false, 'accept takes the version of a migration or --all, and not both.', '20260101000000', '--all'])]
    #[TestWith([false, "accept does not take '20260102000000'.", '20260101000000', '20260102000000'])]
    #[TestWith([true, 'There is no migration 20260101000000_a, in the folders or in the history.', '20260101000000_a'])]
    #[TestWith([true, 'There is no migration a\u{A}, in the folders or in the history.', "a\n"])]
    public function testAcceptSaysWhatItCannotTake(bool $connects, string $message, string ...$typed): void
    {
        $row = $this->changed('20260101000000_a');
        $this->connections(['default' => $connects ? self::database([$row]) : 'throw new LogicException("It connected.")'], '->development("production")');

        $this->assertSame([ExitCode::Usage, '', "{$message}\n\n  bin/migrations accept [<version>] [--all] [--connection=<name>] [-v] [--config=<file>]\n"], $this->type('accept', ...$typed));
        $this->assertFileDoesNotExist('migrations.accepted.json');
    }

    /** Lint checks it too, as it reads the policy file. */
    public function testAFileOfWhatIsAcceptedThatCannotBeReadStopsEveryVerb(): void
    {
        $this->connections(['default' => 'throw new LogicException("It connected.")']);
        $path = $this->folder->write('migrations.accepted.json', '<<<<<<< HEAD');

        foreach (['accept', 'migrate', 'lint'] as $verb) {
            $this->assertSame([ExitCode::Failed, '', <<<TEXT
                {$path} is not JSON, or is not whole. After a merge it can have the marks of git in it. It takes the entries of both sides.

                When it is corrected, this checks every migration:

                  bin/migrations lint

                TEXT], $this->type($verb));
        }
    }

    /**
     * @param array<string, string> $changes
     * @param non-empty-string      $message
     */
    #[TestWith(['format 2', [], 'A newer release of rak200/migrations made the history `app`.`migrations_history`, and this one does not read it. '])]
    #[TestWith(['format 1', ['sql' => '{"format":2,"steps":[]}', 'checksum' => 'a'], 'The SQL was recorded in a form that this release of rak200/migrations does not read. A newer one may.'])]
    public function testAHistoryThatCannotBeReadEndsWithTheSameCommand(string $format, array $changes, string $message): void
    {
        $ran = self::row($this->folder->migration("yield new RawSql('SELECT 1');", 'migrations/20260101000000_a.php'), $changes);
        $this->connections(['default' => self::database([$ran], comment: "rak200/migrations, {$format}")]);

        [$code, $out, $err] = $this->type('status', '--check');

        $this->assertSame([ExitCode::Failed, ''], [$code, $out]);
        $this->assertStringStartsWith($message, $err);
        $this->assertStringEndsWith("\n\nWhen it is corrected, type this again:\n\n  bin/migrations status --check\n", $err);
    }

    #[TestWith(['migrate'])]
    #[TestWith(['down'])]
    #[TestWith(['status'])]
    #[TestWith(['resolve'])]
    #[TestWith(['accept'])]
    #[TestWith(['watch'])]
    #[TestWith(['cancel'])]
    public function testWhatTheDriverSaysOfAFailureIsShownWhenAsked(string $verb): void
    {
        $this->connections(['test' => "throw new PDOException(\"SQLSTATE[HY000] [1045] Access denied for user 'app'@'10.0.0.7'\\n\\x1B[2K\")"]);

        $this->assertSame([ExitCode::Failed, '', <<<TEXT
            The connection 'test' failed: SQLSTATE[HY000] [1045].

            This shows what the driver says, which can name the user and the server:

              bin/migrations {$verb} --connection=test --config=migrations.php -v

            TEXT], $this->type($verb, '--connection=test', '--config=migrations.php'));

        $this->assertSame([ExitCode::Failed, '', <<<TEXT
            The connection 'test' failed: SQLSTATE[HY000] [1045].

            The driver says: SQLSTATE[HY000] [1045] Access denied for user 'app'@'10.0.0.7'
            \\u{1B}[2K

            When it is corrected, type this again:

              bin/migrations {$verb} -v --connection=test

            TEXT], $this->type($verb, '-v', '--connection=test'));
    }

    /** What it takes with no name, too. */
    public function testTheSameCommandHasAllThatWasTyped(): void
    {
        $this->connections(['test' => 'throw new PDOException("SQLSTATE[HY000] [1045] No.")']);

        $this->assertStringEndsWith("\n\n  bin/migrations accept 20260101000000 --connection=test -v\n", $this->type('accept', '--connection=test', '20260101000000')[2]);
    }

    #[TestWith(['watch', "No run is going on in db-1/app.\n"])]
    #[TestWith(['cancel', "No run is going on in db-1/app, so nothing was stopped.\n"])]
    public function testWithNoRunThereIsNothingToDo(string $verb, string $out): void
    {
        $this->connections(['test' => 'throw new LogicException()', 'default' => self::server('[]')]);

        $this->assertSame([ExitCode::Done, $out, ''], $this->type($verb));
    }

    public function testWatchFollowsTheRunOfTheConnectionItIsTold(): void
    {
        $this->connections(['default' => 'throw new LogicException()', 'test' => self::server('FakePdo::series(' . self::IDLE . ', [])')]);

        $this->assertSame([ExitCode::Done, "The run is of deployer, in session 61.\n\nThe run ended.\n", ''], $this->type('watch', '--connection=test'));
        $this->assertSame([500000], $this->pauses);
    }

    public function testCancelEndsWithTheCommandThatSaysWhenTheRunDoes(): void
    {
        $this->connections(['the test' => self::server(self::IDLE)]);

        [$code, $out, $err] = $this->type('cancel', '--config=migrations.php', '--connection=the test');

        $this->assertSame([ExitCode::Busy, ''], [$code, $out]);
        $this->assertStringEndsWith(" after 10 minutes at the most.\n\nThis says when the run ends:\n\n  bin/migrations watch --config=migrations.php '--connection=the test'\n", $err);
        $this->assertCount(100, $this->pauses);
    }

    #[TestWith(['migrate', ' [--dry-run] [--lock-timeout=<limit>] [--allow-out-of-order=<versions>]'])]
    #[TestWith(['down', ' [--to=<version|none>] [--batch] [--dry-run] [--lock-timeout=<limit>]'])]
    #[TestWith(['status', ' [--check]'])]
    #[TestWith(['resolve', ' [--applied=<version>] [--rolled-back=<version>]'])]
    #[TestWith(['resolve', ' [--applied=<version>] [--rolled-back=<version>]', '--applied=20260101000000'])]
    #[TestWith(['baseline', ' --to=<version|none>', '--to=none'])]
    #[TestWith(['watch', ''])]
    #[TestWith(['cancel', '', '--connection=production'])]
    public function testAConnectionHasToBeInThePolicyFile(string $verb, string $usage, string ...$typed): void
    {
        $this->connections(['ci' => self::server('[]'), 'test' => self::server('[]')]);

        $this->assertSame([ExitCode::Usage, '', <<<TEXT
            --connection= has to say one of the connections in the policy file: ci, test.

              bin/migrations {$verb} [--connection=<name>]{$usage} [-v] [--config=<file>]

            TEXT], $this->type($verb, ...$typed));
    }

    public function testAPolicyFileCanHaveNoConnection(): void
    {
        $this->connections([]);

        $this->assertSame([ExitCode::Failed, '', <<<'TEXT'
            The policy has no connection named 'default'. connect() adds one.

            When it is corrected, this checks every migration:

              bin/migrations lint

            TEXT], $this->type('watch'));
    }

    /** @param string $answer what is wrong with the connection */
    #[TestWith(['mysql', '12.3.4-MariaDB', 'db-2/app', 'This is the database db-2/app, and the connection is for db-1/app. Nothing ran on it.'])]
    #[TestWith(['sqlite', '3.45.1', 'app', 'Migrations run on MariaDB from 12.3 and on PostgreSQL from 18, and this server is neither.'])]
    public function testAWrongConnectionEndsWithTheSameCommand(string $driver, string $version, string $name, string $answer): void
    {
        $this->connections(['default' => "new Connection(new FakePdo('{$driver}', '{$version}', ['SELECT CONCAT' => '{$name}']), 'production', 'db-1/app')"]);

        $this->assertSame([ExitCode::Failed, '', <<<TEXT
            {$answer}

            When it is corrected, type this again:

              bin/migrations cancel --connection=default --config=migrations.php

            TEXT], $this->type('cancel', '--connection=default', '--config=migrations.php'));
    }

    public function testWithNoLockARunCannotBeFound(): void
    {
        $this->connections(['default' => self::server('[]')], '->turnOffIn("production", Rule::OneRun)');

        foreach (['watch', 'cancel'] as $verb) {
            $this->assertSame([ExitCode::Failed, '', "A run is found by its lock, and in production it takes none: the policy file turns Rule::OneRun off.\n"], $this->type($verb));
        }
    }

    public function testThePolicyFileCanBeSomewhereElse(): void
    {
        $path = $this->folder->write('config/database.php', "<?php return Rak200\\Migrations\\Policy::create()->targets(pgsql: '18')->folders('../migrations');");
        $this->folder->mkdir('migrations');

        $this->assertSame([ExitCode::Done, "Migrations: 0. Warnings: 0. Errors: 0.\n", ''], $this->type('lint', "--config={$path}"));
        $this->assertSame(ExitCode::Done, $this->type('lint', '--config=config/database.php')[0]);
    }

    public function testAMistakeInThePolicyFileEndsWithTheCommandThatChecksIt(): void
    {
        $this->folder->write('config/a=b.php', "<?php\nreturn Rak200\\Migrations\\Policy::create()->targets(pgsql: '15');");

        $this->assertSame([ExitCode::Failed, '', <<<'TEXT'
            config/a=b.php, line 2: Migrations run on MariaDB from 12.3 and on PostgreSQL from 18.

            When it is corrected, this checks every migration:

              bin/migrations lint --config=config/a=b.php

            TEXT], $this->type('make', 'a', '--module=b', '--config=config/a=b.php'));
    }

    public function testAPathWithASpaceIsQuotedInTheNextCommand(): void
    {
        $this->folder->write('my app/migrations.php', '<?php return 1;');

        $this->assertStringEndsWith("\n\n  bin/migrations lint '--config=my app/migrations.php'\n", $this->type('lint', '--config=my app/migrations.php')[2]);
    }

    #[DataProvider('files')]
    public function testWithNoPolicyFileNothingRuns(string $file, string ...$typed): void
    {
        $this->folder->mkdir('folder');

        $this->assertSame([ExitCode::Usage, '', <<<TEXT
            There is no policy file {$file}. Type this at the project's root, or say where the file is with --config=.

              bin/migrations lint [--config=<file>]

            TEXT], $this->type('lint', ...$typed));
    }

    /** @return iterable<string, list<string>> */
    public static function files(): iterable
    {
        yield 'in the current folder' => ['migrations.php'];

        yield 'where it was said to be' => ['other.php', '--config=other.php'];

        yield 'when it is a folder' => ['folder', '--config=folder'];
    }

    #[DataProvider('wrong')]
    public function testWhatIsTypedWrongRunsNothing(string $message, string $usage, string ...$typed): void
    {
        $this->policy("->targets(pgsql: '18')->folders('migrations')");

        $this->assertSame([ExitCode::Usage, '', "{$message}\n\n  bin/migrations {$usage} [--config=<file>]\n"], $this->type(...$typed));
        $this->assertDirectoryDoesNotExist("{$this->folder->path}/migrations");
    }

    /** @return iterable<string, list<string>> */
    public static function wrong(): iterable
    {
        yield 'an option there is not' => ['make has no option --modul.', 'make <name> [--module=<module>]', 'make', 'a', '--modul=b'];

        yield 'an option of another verb' => ['lint has no option --target.', 'lint', 'lint', '--target=pgsql'];

        yield 'an option in its short form' => ['sql has no option -t.', 'sql [--target=<engine>]', 'sql', '-t'];

        yield 'an option with no value' => ['--module needs a value, as in --module=<module>.', 'make <name> [--module=<module>]', 'make', 'a', '--module'];

        yield 'an option with an empty value' => ['--config needs a value, as in --config=<file>.', 'lint', 'lint', '--config='];

        yield 'an option with a value it does not take' => ['--check takes no value.', 'status [--connection=<name>] [--check] [-v]', 'status', '--check=yes'];

        yield 'an option that takes none, with an empty one' => ['-v takes no value.', 'watch [--connection=<name>] [-v]', 'watch', '-v='];

        yield 'an option that takes none, twice' => ['--check is there twice.', 'status [--connection=<name>] [--check] [-v]', 'status', '--check', '--check'];

        yield 'an option twice' => ['--module is there twice.', 'make <name> [--module=<module>]', 'make', 'a', '--module=b', '--module=c'];

        yield 'an option that has to be there, with no value' => ['--to needs a value, as in --to=<version|none>.', 'baseline [--connection=<name>] --to=<version|none> [-v]', 'baseline', '--to='];

        yield 'no name' => ['make needs a <name>.', 'make <name> [--module=<module>]', 'make'];

        yield 'a name with spaces, and no quotes' => ["make does not take 'plan'.", 'make <name> [--module=<module>]', 'make', 'add', 'plan', 'to'];

        yield 'something after a verb that takes nothing' => ["lint does not take 'a'.", 'lint', 'lint', 'a', 'b'];
    }

    public function testWithNoVerbItSaysWhatThereIs(): void
    {
        $this->assertSame([ExitCode::Usage, '', self::HELP], $this->type());
        $this->assertSame([ExitCode::Usage, '', "There is no 'lnt'.\n\n" . self::HELP], $this->type('lnt'));
    }

    #[DataProvider('helps')]
    public function testHelpRunsNothing(string ...$typed): void
    {
        $this->policy("->targets(pgsql: '18')->folders('migrations')");

        $this->assertSame([ExitCode::Done, self::HELP, ''], $this->type(...$typed));
        $this->assertDirectoryDoesNotExist("{$this->folder->path}/migrations");
    }

    /** @return iterable<string, list<string>> */
    public static function helps(): iterable
    {
        yield 'alone' => ['--help'];

        yield 'short' => ['-h'];

        yield 'after a verb' => ['make', 'a', '--help'];
    }

    public function testAnythingElseThatFailsIsAFailureToo(): void
    {
        $this->policy("->targets(pgsql: '18')->folders('migrations')");
        $this->folder->mkdir('migrations');
        $err = '';

        $code = new Console(
            static fn (string $text): never => throw new RuntimeException('The disk is full.'),
            static function (string $text) use (&$err): void {
                $err .= $text;
            },
            null
        )->run(['bin/migrations', 'lint']);

        $this->assertSame(ExitCode::Failed, $code);
        $this->assertStringStartsWith("The disk is full.\n\nRuntimeException in " . __FILE__ . ', line ', $err);
        $this->assertStringEndsWith("\n", $err);
    }

    public function testWithNoArgumentsAtAllItStillHasAName(): void
    {
        $err = '';

        new Console(static function (): void {}, static function (string $text) use (&$err): void {
            $err .= $text;
        }, null)->run([]);

        $this->assertStringStartsWith('migrations make <name>', $err);
    }

    /**
     * Writes the policy of a project that connects.
     *
     * @param array<string, string> $connections the code that gives each one, by its name
     * @param string                $folder      where its migrations are
     */
    private function connections(array $connections, string $calls = '', string $folder = 'migrations'): void
    {
        foreach ($connections as $name => $code) {
            $calls .= "->connect('{$name}', static fn () => {$code})";
        }

        $this->folder->write('migrations.php', <<<PHP
            <?php

            use Rak200\\Migrations\\Connection;
            use Rak200\\Migrations\\Policy;
            use Rak200\\Migrations\\Rule;
            use Rak200\\Migrations\\Tests\\Fixtures\\FakePdo;

            return Policy::create()->targets('12.3')->folders('{$folder}'){$calls};
            PHP);
    }

    /** The code of a connection to a server that shows a run, or none. */
    private static function server(string $runs): string
    {
        return "new Connection(new FakePdo('mysql', '12.3.4-MariaDB', ['SELECT CONCAT' => 'db-1/app', 'SELECT l.' => {$runs}]), 'production', 'db-1/app')";
    }

    /**
     * The code of a connection to a database, with a history when something ran.
     *
     * @param list<array<string, null|int|string>> $rows
     * @param string                               $more the code of other answers, which come first
     */
    private static function database(array $rows, string $runs = '[]', string $comment = 'rak200/migrations, format 1', string $more = ''): string
    {
        // With no attempt there is no table yet, and the database is empty.
        [$comment, $tables] = $rows === [] ? ['false', 0] : ["'{$comment}'", 1];
        $rows = var_export($rows, true);

        return "new Connection(new FakePdo('mysql', '12.3.4-MariaDB', [{$more}'SELECT CONCAT' => 'db-1/app', 'SELECT l.' => {$runs}, 'SELECT table_comment' => {$comment}, 'SELECT EXISTS' => {$tables}, 'SELECT h.*' => {$rows}]), 'production', 'db-1/app')";
    }

    /**
     * What the history has of a migration that ran.
     *
     * @param array<string, int|string> $changes
     *
     * @return array<string, null|int|string>
     */
    private static function row(MigrationFile $file, array $changes = []): array
    {
        $planned = new PlannedMigration($file, new Target(new MariaDbDialect('12.3.4')));
        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());

        return $changes + [
            'id' => 1,
            'module' => null,
            'version' => $file->version->value,
            'name' => $file->name,
            'direction' => 'up',
            'state' => 'done',
            'batch' => 1,
            'checksum' => $recorded->checksum,
            'file_checksum' => $recorded->fileChecksum,
            'dialect' => 'mariadb',
            'dialect_version' => '12.3.4',
            'sql' => $recorded->sql,
            'down_sql' => $recorded->downSql,
            'sql_builder_version' => $recorded->release,
            'statements_total' => 1,
            'statements_done' => 1,
            'error_code' => null,
            'started_at' => '2026-12-26 14:18:40.878583',
            'finished_at' => '2026-12-26 14:18:41.000000',
            'flags' => '[]',
        ];
    }

    /**
     * Writes a migration, and gives what the history has of it: the SQL that it gave before something outside its
     * file changed.
     *
     * @param string      $name    its module, when it is in one, its version and its name
     * @param null|string $release the release that wrote what ran, or null when nothing says which
     * @param null|string $now     the body of its `up()`
     *
     * @return array<string, null|int|string>
     */
    private function changed(string $name, ?string $release = '0.20.0', ?string $now = null): array
    {
        [$file, $module] = [...array_reverse(explode('/', $name)), null];
        $folder = $module === null ? 'migrations' : "modules/{$module}";
        $row = self::row($this->folder->migration("yield new RawSql('SELECT \"{$file}\" NULL');", "{$folder}/{$file}.php"));

        return [
            'module' => $module,
            'file_checksum' => $this->folder->migration($now ?? "yield new RawSql('SELECT \"{$file}\"');", "{$folder}/{$file}.php")->checksum(),
            'sql_builder_version' => $release,
        ] + $row;
    }

    /** @return list<array<string, null|int|string>> what the history has of others: one that is as it was, one that stopped, and one that never ran */
    private function others(): array
    {
        $this->folder->migration("yield new RawSql('SELECT 7');", 'migrations/20260201000000_pending.php');

        return [
            self::row($this->folder->migration("yield new RawSql('SELECT 8');", 'migrations/20251231000000_other.php')),
            self::row($this->folder->migration("yield new RawSql('SELECT 9');", 'migrations/20260202000000_stopped.php'), ['state' => 'stopped']),
        ];
    }

    /** @return list<string> the migrations in the file of what is accepted */
    private static function accepted(string $path): array
    {
        /** @var array{accepted: list<array{migration: string}>} $read */
        $read = json_decode((string) file_get_contents($path), true);

        return array_map(static fn (array $entry): string => $entry['migration'], $read['accepted']);
    }

    /** @return list<list<mixed>> each attempt that the last command added: the module, the version, the name and the direction */
    private static function added(): array
    {
        $server = $GLOBALS['server'] ?? null;
        unset($GLOBALS['server']);
        self::assertInstanceOf(FakePdo::class, $server);
        $added = array_filter($server->ran, static fn (array $ran): bool => str_starts_with($ran[0], 'INSERT INTO `app`.`migrations_history`'));

        return array_values(array_map(static fn (array $ran): array => array_slice($ran[1], 0, 4), $added));
    }

    /** Writes the policy of the project. It never connects, as these verbs use no database. */
    private function policy(string $calls): void
    {
        $this->folder->write('migrations.php', "<?php return Rak200\\Migrations\\Policy::create(){$calls}->connect('default', static fn () => throw new LogicException('It connected.'));");
    }

    /** @return array{ExitCode, string, string} how it ended, and what went to each output */
    private function type(string ...$typed): array
    {
        $out = '';
        $err = '';

        $code = new Console(
            static function (string $text) use (&$out): void {
                $out .= $text;
            },
            static function (string $text) use (&$err): void {
                $err .= $text;
            },
            $this->read,
            $this->command,
            function (int $microseconds): void {
                $this->pauses[] = $microseconds;
            }
        )->run(['bin/migrations', ...array_values($typed)]);

        return [$code, $out, $err];
    }
}
