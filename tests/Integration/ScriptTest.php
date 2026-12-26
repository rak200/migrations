<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;

use function array_values;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function http_get_last_response_headers;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function rtrim;
use function str_replace;
use function stream_context_create;
use function stream_get_contents;
use function stream_select;
use function stream_socket_get_name;
use function stream_socket_server;
use function substr_count;
use function usleep;

/**
 * The script itself, in a process of its own.
 *
 * @internal
 */
#[CoversNothing]
final class ScriptTest extends TestCase
{
    private const string POLICY = "return Rak200\\Migrations\\Policy::create()->targets(pgsql: '18')->folders('migrations');";

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        $this->folder->write('migrations.php', '<?php ' . self::POLICY);
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    public function testAProjectGoesFromItsFirstMigrationToItsSql(): void
    {
        [$made, $path] = $this->execute('make', 'create_users');
        $this->assertSame(0, $made);
        $this->assertFileExists(rtrim($path));

        [$unwritten, , $err] = $this->execute('sql');
        $this->assertSame(1, $unwritten);
        $this->assertStringContainsString(', step 1: This migration has no steps yet.', $err);

        file_put_contents(rtrim($path), str_replace(
            "throw new LogicException('This migration has no steps yet.')",
            "yield new Rak200\\Migrations\\RawSql(pgsql: 'CREATE TABLE users (id INT)')",
            (string) file_get_contents(rtrim($path))
        ));
        $this->assertSame([0, '-- ' . rtrim($path) . "\nCREATE TABLE users (id INT);\n\n", ''], $this->execute('sql'));
        $this->assertSame([0, "Migrations: 1. Warnings: 0. Errors: 0.\n", ''], $this->execute('lint'));
    }

    public function testAnUnknownOptionExitsWithTwo(): void
    {
        [$code, $out, $err] = $this->execute('make', 'a', '--force');

        $this->assertSame([2, ''], [$code, $out]);
        $this->assertStringStartsWith('make has no option --force.', $err);
        $this->assertDirectoryDoesNotExist("{$this->folder->path}/migrations");
    }

    #[DataProvider('files')]
    public function testAFileOfTheProjectCannotMakeAFailureLookDone(string $file, string $code, string $message): void
    {
        $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1');", 'migrations/20260101000000_a.php');
        $this->folder->write($file, "<?php\n{$code}");

        [$exit, , $err] = $this->execute('lint');

        $this->assertSame(1, $exit, $err);
        $this->assertStringContainsString($message, $err);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function files(): iterable
    {
        yield 'a policy that exits' => ['migrations.php', 'exit(0);', 'The command stopped before its end, in a file that it was reading.'];

        yield 'a policy that dies with a message' => ['migrations.php', "die('No configuration.');", 'The command stopped before its end, in a file that it was reading.'];

        yield 'a migration with a fatal error' => ['migrations/20260101000000_a.php', 'interface A { function a(int $a); } class B implements A { function a() {} }', 'The command stopped before its end, in a file that it was reading.'];

        yield 'a variable that does not exist' => ['migrations.php', '$a = $b;' . self::POLICY, 'migrations.php, line 2: Undefined variable $b'];
    }

    public function testWhatIsDeprecatedStillRunsAndStaysOutOfTheSql(): void
    {
        $path = $this->folder->migration("trigger_error('This is old.', E_USER_DEPRECATED); yield new RawSql(pgsql: 'SELECT 1');", 'migrations/20260101000000_a.php')->path;

        [$code, $out, $err] = $this->execute('sql');

        $this->assertSame([0, "-- {$path}\nSELECT 1;\n\n"], [$code, $out]);
        $this->assertStringContainsString('This is old.', $err);
    }

    public function testWhatAFilePrintsStaysOutOfTheSql(): void
    {
        $path = $this->folder->migration("echo 'Left here.'; yield new RawSql(pgsql: 'SELECT 1');", 'migrations/20260101000000_a.php')->path;

        $this->assertSame([0, "-- {$path}\nSELECT 1;\n\n", 'Left here.'], $this->execute('sql'));
    }

    public function testTheSqlIsWholeWhereTheOutputDoesNotBlock(): void
    {
        $this->folder->migration('yield new RawSql(pgsql: array_fill(0, 5000, "SELECT 1 AS " . str_repeat("a", 200)));', 'migrations/20260101000000_a.php');

        // A program that leaves its own output like that, and hands it over.
        $parent = 'stream_set_blocking(STDOUT, false); exit(proc_close(proc_open([PHP_BINARY, $argv[1], "sql"], [1 => STDOUT], $pipes)));';
        $process = proc_open([PHP_BINARY, '-r', $parent, self::script()], [1 => ['pipe', 'w']], $pipes, $this->folder->path);
        $this->assertIsResource($process);

        // Read only after the pipe is full.
        $read = [$pipes[1]];
        $none = null;
        stream_select($read, $none, $none, 10);
        usleep(100_000);

        $this->assertSame(5000, substr_count((string) stream_get_contents($pipes[1]), ";\n"));
        $this->assertSame(0, proc_close($process));
    }

    public function testAWarningThatACallHidesIsNoFailure(): void
    {
        $this->folder->migration('$a = @file_get_contents("nothing"); yield new RawSql(pgsql: "SELECT 1");', 'migrations/20260101000000_a.php');

        $this->assertSame([0, "Migrations: 1. Warnings: 0. Errors: 0.\n", ''], $this->execute('lint'));
    }

    public function testItRefusesToRunFromTheWeb(): void
    {
        // A port that is free now. The server that has it is closed for PHP's own to take it.
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($free);
        $address = (string) stream_socket_get_name($free, false);
        fclose($free);

        $server = proc_open([PHP_BINARY, '-S', $address, self::script()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->folder->path);
        $this->assertIsResource($server);

        try {
            $body = false;

            for ($try = 0; $body === false && $try < 100; ++$try) {
                usleep(50_000);
                $body = @file_get_contents("http://{$address}/make/a", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            }

            $this->assertSame("This command runs in a terminal.\n", $body);
            $this->assertStringContainsString(' 403 ', (http_get_last_response_headers() ?? [''])[0]);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** @return array{int, string, string} the exit code, and what went to each output */
    private function execute(string ...$typed): array
    {
        $process = proc_open([PHP_BINARY, self::script(), ...array_values($typed)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->folder->path);
        $this->assertIsResource($process);

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    private static function script(): string
    {
        return dirname(__DIR__, 2) . '/bin/migrations';
    }
}
