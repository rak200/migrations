<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Console;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use RuntimeException;

use function array_values;
use function chdir;
use function getcwd;
use function glob;
use function rtrim;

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

        The policy file says where the migrations are, and for which servers. It is migrations.php in the current folder, unless --config= says another.

        TEXT;

    private TemporaryFolder $folder;

    private string $current;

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
            config/a=b.php, line 2: Migrations run on PostgreSQL from 18, and this dialect is for 15.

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

        yield 'an option twice' => ['--module is there twice.', 'make <name> [--module=<module>]', 'make', 'a', '--module=b', '--module=c'];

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
            }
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
        })->run([]);

        $this->assertStringStartsWith('migrations make <name>', $err);
    }

    /** Writes the policy of the project. It never connects, as no verb here uses a database. */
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
            }
        )->run(['bin/migrations', ...array_values($typed)]);

        return [$code, $out, $err];
    }
}
