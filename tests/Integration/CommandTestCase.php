<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use Closure;
use PDO;
use Rak200\Migrations\Console;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\Migration;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Tests\Fixtures\RunningCommand;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;

use function dirname;
use function explode;
use function getenv;
use function preg_match;
use function preg_replace;
use function str_replace;
use function var_export;

/**
 * A test that types the command of a project, or starts it in a process. The project has a folder and a
 * database of its own.
 */
abstract class CommandTestCase extends DatabaseTestCase
{
    /** The database that a test makes. On MariaDB it can make another too, with `_migrations` after the name. */
    protected const string DATABASE = 'migrations_app';

    /** The user of the project, who has every right on that database, and no other. */
    protected const string USER = 'migrations_user';

    /** What the policy has where the environment of the project is for development. It is production otherwise. */
    protected const string DEVELOPMENT = "->development('test')";

    /** Another user, who on MariaDB can read that database, and on PostgreSQL connect to it. */
    protected const string OTHER = 'migrations_other';

    protected TemporaryFolder $folder;

    /** The engine of the test, once it made the database there. */
    private ?Engine $engine = null;

    /** @var list<RunningCommand> what a test started, which ends with it */
    private array $started = [];

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        $this->folder->mkdir('migrations');
    }

    protected function tearDown(): void
    {
        foreach ($this->started as $command) {
            $command->kill();
            $command->end();
        }

        $this->folder->remove();

        if ($this->engine === null) {
            return;
        }

        $administrator = $this->administrator($this->engine);

        // The test can still have connections, and a runner that was killed leaves its statement.
        if ($this->engine === Engine::MariaDB) {
            $administrator->exec('KILL USER ' . self::USER);
            $administrator->exec('KILL USER ' . self::OTHER);
        }

        foreach ([self::DATABASE, self::DATABASE . '_migrations'] as $database) {
            $administrator->exec("DROP DATABASE IF EXISTS {$database}" . ($this->engine === Engine::PostgreSQL ? ' WITH (FORCE)' : ''));
        }

        $administrator->exec('DROP USER IF EXISTS ' . self::USER . ', ' . self::OTHER);
    }

    /** Makes the database and its users, and gives a connection to it with every right. */
    protected function make(Engine $engine): PDO
    {
        $administrator = $this->administrator($engine);
        $password = $administrator->quote((string) getenv('TEST_DATABASE_PASSWORD'));
        $this->engine = $engine;

        foreach ([self::USER, self::OTHER] as $user) {
            $administrator->exec("CREATE USER {$user} " . ($engine === Engine::MariaDB ? 'IDENTIFIED BY ' : 'PASSWORD ') . $password);
        }

        if ($engine === Engine::MariaDB) {
            $administrator->exec('CREATE DATABASE ' . self::DATABASE);
            $administrator->exec('GRANT ALL ON ' . self::DATABASE . '.* TO ' . self::USER);
            $administrator->exec('GRANT SELECT ON ' . self::DATABASE . '.* TO ' . self::OTHER);
        } else {
            $administrator->exec('CREATE DATABASE ' . self::DATABASE . ' OWNER ' . self::USER);
        }

        return $this->administrator($engine, self::DATABASE);
    }

    /** The engine of the test, which made its database there. */
    final protected function engine(): Engine
    {
        return $this->engine ?? self::fail('The test made no database.');
    }

    /**
     * Writes a migration of the project in raw SQL, the same on both servers.
     *
     * @param string $name the two last digits of its version, and its name, such as `00_plans`
     */
    final protected function file(string $name, string ...$statements): MigrationFile
    {
        return $this->build($name, 'yield new RawSql(' . ($list = var_export($statements, true)) . ", {$list});");
    }

    /**
     * Writes a migration of the project, with the body of its `up()`.
     *
     * @param string                  $name      as in {@see self::file()}
     * @param class-string<Migration> $interface what it implements
     * @param null|string             $down      the body of its `down()`, or null when it has none
     */
    final protected function build(string $name, string $body, string $interface = Migration::class, ?string $down = null): MigrationFile
    {
        return $this->folder->migration($body, "migrations/202601010000{$name}.php", $interface, $down);
    }

    /**
     * Types a command, and says how it ended, and what went to each output. What changes from one run to
     * the next has letters in its place: the server, the folder of the project, and the times.
     *
     * @param string                   $typed the verb and its options, with a space between them
     * @param null|string              $user  who connects, or null for one with every right
     * @param string                   $calls what else the policy has
     * @param null|Closure(int): mixed $pause what happens in the place of each pause
     * @param null|Closure(): string   $read  what a person types, or null with no terminal
     *
     * @return array{ExitCode, string, string}
     */
    final protected function type(string $typed, ?string $user = self::USER, string $calls = '', ?Closure $pause = null, ?Closure $read = null): array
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
            $read,
            pause: $pause
        )->run(['bin/migrations', ...explode(' ', $typed), '--config=' . $this->policy($user, $calls)]);

        return [$code, $this->letters($out), $this->letters($err)];
    }

    /**
     * Starts `migrate` in a process of its own, and gives it back at its first migration. It has the lock then.
     *
     * @param string $options with a space between them
     */
    final protected function startMigrate(string $options = '--lock-timeout=none'): RunningCommand
    {
        return $this->startRun("migrate {$options}");
    }

    /**
     * Starts a run, as {@see self::startMigrate()} does.
     *
     * @param string $typed the verb and its options, with a space between them
     * @param string $calls what else the policy has
     */
    final protected function startRun(string $typed, string $calls = ''): RunningCommand
    {
        $command = $this->start($this->command($typed, $calls));
        // The database, an empty line, and the name of the migration.
        $said = $command->line() . $command->line() . $command->line();

        if (preg_match('~^[^\n]+\n\n[\w/]+\n$~D', $said) !== 1) {
            self::fail("It did not begin. It says: {$said}" . $command->end()[2]);
        }

        return $command;
    }

    /**
     * What starts the command of the project in a process of its own.
     *
     * @param string $typed the verb and its options, with a space between them
     * @param string $calls what else the policy has
     *
     * @return non-empty-list<string>
     */
    final protected function command(string $typed, string $calls = ''): array
    {
        return [PHP_BINARY, dirname(__DIR__, 2) . '/bin/migrations', ...explode(' ', $typed), '--config=' . $this->policy(calls: $calls)];
    }

    /**
     * Starts a command that ends with the test.
     *
     * @param list<string> $command
     */
    final protected function start(array $command, bool $hasTerminal = false): RunningCommand
    {
        return $this->started[] = new RunningCommand($command, $hasTerminal);
    }

    /**
     * Types a command at a terminal, and then an answer to its question.
     *
     * @param string $typed the verb and its options, with a space between them
     *
     * @return array{int, string} how it ended, and all that is there, with what was typed
     */
    final protected function answer(string $typed, string $answer): array
    {
        $command = $this->start($this->command($typed), true);
        $said = $command->until('Type yes: ');
        $command->type($answer);
        [$code, $rest] = $command->end();

        return [$code, $this->letters(self::withoutWatch(str_replace("\r\n", "\n", $said . $rest)))];
    }

    /**
     * Waits for the end of a run that a test started.
     *
     * @return array{int, string, string} its exit code, and what it said since its last line that was read
     */
    final protected function end(RunningCommand $runner): array
    {
        [$code, $out, $err] = $runner->end();

        return [$code, $this->letters(self::withoutWatch($out)), $this->letters($err)];
    }

    /**
     * What a run said, without what the `watch` beside it says of a statement that takes a second or more.
     * On a slow machine that can be any of them.
     */
    final protected static function withoutWatch(string $text): string
    {
        return (string) preg_replace('~^  (?!Applied |Undone |Another )\S.*\n(?=    \d+ s: )|^    \d+ s: .*\n~m', '', $text);
    }

    /** The text, with letters in the place of what changes from one run to the next. */
    final protected function letters(string $text): string
    {
        return (string) preg_replace(
            ['~[^\s/]+/' . self::DATABASE . '\b~', '~\d{4}-\d\d-\d\d \d\d:\d\d UTC~', '~\b\d+ s: ~', '~(Applied|Undone) in \d+\.\d s~'],
            ['SERVER/' . self::DATABASE, 'YYYY-MM-DD HH:MM UTC', 'N s: ', '$1 in N s'],
            str_replace([$this->folder->path, dirname(__DIR__, 2) . '/bin/'], ['PROJECT', 'bin/'], $text)
        );
    }

    /** The table of the history, for SQL. */
    final protected function history(): string
    {
        return match ($this->engine()) {
            Engine::MariaDB => 'migrations_history',
            Engine::PostgreSQL => 'migrations.history',
        };
    }

    /** @return list<mixed> each attempt: the name, the run, the direction, the state, and how many statements ran */
    final protected function attempts(string $name = '%'): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT CONCAT(name, ' ', batch, ' ', direction, ' ', state, ' ', statements_done, '/', statements_total) FROM {$this->history()} WHERE name LIKE '{$name}' ORDER BY id");
    }

    /** @return list<mixed> every table of the database, the history included */
    final protected function tables(): array
    {
        return self::values($this->administrator($this->engine(), self::DATABASE), "SELECT table_name FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND " . match ($this->engine()) {
            Engine::MariaDB => 'table_schema = DATABASE()',
            Engine::PostgreSQL => "table_schema NOT IN ('pg_catalog', 'information_schema')",
        } . ' ORDER BY 1');
    }

    /**
     * Writes the policy file of the project, and gives its path.
     *
     * @param null|string $user  who connects, or null for one with every right
     * @param string      $calls what else it has
     */
    private function policy(?string $user = self::USER, string $calls = ''): string
    {
        $user ??= $this->engine() === Engine::MariaDB ? 'root' : (string) getenv('TEST_DATABASE_USER');

        return $this->folder->write('migrations.php', <<<PHP
            <?php

            use Rak200\\Migrations\\Connection;
            use Rak200\\Migrations\\Policy;
            use Rak200\\Migrations\\Rule;

            return Policy::create()
                ->targets('12.3', '18'){$calls}
                ->folders('migrations')
                ->turnOff(Rule::RightDatabase)
                ->connect('default', static fn () => new Connection(new PDO('{$this->dsn($this->engine(), self::DATABASE)}', '{$user}', (string) getenv('TEST_DATABASE_PASSWORD')), 'test'));
            PHP);
    }
}
