<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use InvalidArgumentException;
use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\Exception\InvalidCommandException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\Utils\Arr;
use Rak200\Utils\File;
use Rak200\Utils\Iter;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;
use Throwable;

use function escapeshellarg;

/**
 * The command that a project runs in a terminal, with a verb such as `lint`.
 *
 * It reads what was typed, writes what the verb gives, and says how it ended. The work itself is in
 * other classes, for a project with a console of its own.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Console
{
    /** Each verb: what it takes, the options that only it has, with their values or null for none, and what it does. */
    private const array VERBS = [
        'make' => ['<name>', ['--module' => '<module>'], 'Writes a new migration, and prints its path.'],
        'sql' => [null, ['--target' => '<engine>'], 'Prints the SQL of every migration, for one of the servers: mariadb or pgsql.'],
        'lint' => [null, [], 'Checks every migration for every server, and warns of what is risky. It exits 1 for an error.'],
        'status' => [null, ['--connection' => '<name>', '--check' => null, '-v' => null], 'Says which migrations a database has, and which are pending. With --check, it exits 3 when some are, and 1 when something would stop a run.'],
        'watch' => [null, ['--connection' => '<name>', '-v' => null], 'Says what a run is doing on the server, and what it waits for, until it ends.'],
        'cancel' => [null, ['--connection' => '<name>', '-v' => null], 'Stops the run that is going on, and its statement on the server.'],
    ];

    /**
     * Takes where to write.
     *
     * @param Closure(string): void    $out   what a verb gives, such as SQL
     * @param Closure(string): void    $err   what went wrong, and what to type next
     * @param null|Closure(int): mixed $pause lets some microseconds pass, in the place of `usleep()`
     */
    public function __construct(private Closure $out, private Closure $err, private ?Closure $pause = null) {}

    /**
     * Runs what was typed.
     *
     * @param list<string> $arguments the name of the program, and then the rest, as in `$argv`
     */
    public function run(array $arguments): ExitCode
    {
        $program = $arguments[0] ?? 'migrations';
        [$options, $words] = Arr::partition(
            Arr::slice($arguments, 1),
            static fn (string $argument): bool => Str::startsWith($argument, '-')
        );
        $verb = $words[0] ?? '';

        if (Arr::contains($options, '--help') || Arr::contains($options, '-h')) {
            ($this->out)(self::help($program));

            return ExitCode::Done;
        }

        // Not Arr::hasKey(), which does not tell the analyser that it is one of them.
        if (!isset(self::VERBS[$verb])) {
            ($this->err)(($words === [] ? '' : "There is no '{$verb}'.\n\n") . self::help($program));

            return ExitCode::Usage;
        }

        try {
            $code = $this->verb($verb, self::operand($verb, Arr::slice($words, 1)), self::options($verb, $options));

            if ($code === ExitCode::Busy) {
                ($this->err)("\nThis says when the run ends:\n\n  " . self::next($program, 'watch', $options) . "\n");
            }

            return $code;
        } catch (InvalidCommandException $error) {
            ($this->err)("{$error->getMessage()}\n\n  " . self::usage($program, $verb) . "\n");

            return ExitCode::Usage;
        } catch (InvalidMigrationException|InvalidPolicyException $error) {
            ($this->err)("{$error->getMessage()}\n\nWhen it is corrected, this checks every migration:\n\n  " . self::next($program, 'lint', $options) . "\n");

            return ExitCode::Failed;
        } catch (ConnectionException|HistoryException|InvalidRecordException|UnsupportedTargetException $error) {
            // Not without being asked, since it can name the user and the server.
            $said = $error instanceof ConnectionException ? $error->getPrevious()?->getMessage() : null;
            $isSaid = $said !== null && Arr::contains($options, '-v');

            ($this->err)("{$error->getMessage()}\n\n" . match (true) {
                $isSaid => 'The driver says: ' . Printable::text($said) . "\n\nWhen it is corrected, type this again:\n\n  ",
                $said !== null => "This shows what the driver says, which can name the user and the server:\n\n  ",
                default => "When it is corrected, type this again:\n\n  ",
            } . self::next($program, $verb, $said === null || $isSaid ? $options : [...$options, '-v']) . "\n");

            return ExitCode::Failed;
        } catch (Throwable $error) {
            ($this->err)("{$error->getMessage()}\n\n" . $error::class . " in {$error->getFile()}, line {$error->getLine()}\n");

            return ExitCode::Failed;
        }
    }

    /** @param array<string, string> $options */
    private function verb(string $verb, string $operand, array $options): ExitCode
    {
        $path = $options['--config'] ?? 'migrations.php';

        if (!File::isFile($path)) {
            throw new InvalidCommandException("There is no policy file {$path}. Type this at the project's root, or say where the file is with --config=.");
        }

        $policy = Policy::load($path);

        return match ($verb) {
            'make' => $this->make($policy, $operand, $options['--module'] ?? null),
            'sql' => $this->sql($policy, $options['--target'] ?? null),
            'lint' => $this->lint($policy),
            'status' => $this->status($policy, self::database($policy, $options['--connection'] ?? 'default'), Arr::hasKey($options, '--check')),
            default => $this->reach($verb, $policy, self::database($policy, $options['--connection'] ?? 'default')),
        };
    }

    private function make(Policy $policy, string $name, ?string $module): ExitCode
    {
        try {
            $file = $policy->folders->create($name, $module);
        } catch (InvalidArgumentException $error) {
            throw new InvalidCommandException($error->getMessage(), previous: $error);
        }

        ($this->out)("{$file->path}\n");

        return ExitCode::Done;
    }

    private function sql(Policy $policy, ?string $target): ExitCode
    {
        $names = Arr::keys($policy->targets);
        $target ??= Arr::count($names) === 1 ? $names[0] : '';

        if (!Arr::contains($names, $target)) {
            throw new InvalidCommandException('--target= has to say one of the servers in the policy file: ' . Str::join($names, ', ') . '.');
        }

        $plan = new Plan($policy->targets[$target], $policy->folders->migrations(), $policy->off());
        $sql = '';

        foreach ($plan->migrations as $migration) {
            $sql .= "-- {$migration->file->path}\n";

            foreach ($migration->steps as $step) {
                foreach ($step->statements as $statement) {
                    $sql .= "{$statement->toDebugSql()};\n";
                }
            }

            $sql .= "\n";
        }

        // Only now, since a value with no written form, such as INF, ends it halfway.
        ($this->out)($sql);

        return ExitCode::Done;
    }

    private function lint(Policy $policy): ExitCode
    {
        $files = $policy->folders->migrations();
        $lint = new Lint($policy->targets, $files, $policy->off());
        $this->found('Migrations: ' . Arr::count($files), $lint->warnings, $lint->errors);

        return $lint->errors === [] ? ExitCode::Done : ExitCode::Failed;
    }

    private function status(Policy $policy, Database $database, bool $check): ExitCode
    {
        $status = Status::of($database, $policy);
        $pending = Arr::filter($status->migrations, static fn (MigrationStatus $migration): bool => $migration->standing->isPending());

        ($this->out)("{$database->name}, {$database->environment}" . ($status->isBusy ? '. A run is going on, so this can change at any moment.' : '') . "\n\n");

        foreach ($status->migrations as $migration) {
            ($this->out)("{$migration}\n");
        }

        if ($status->migrations !== []) {
            ($this->out)("\n");
        }

        $this->found('Migrations: ' . Arr::count($status->migrations) . '. Pending: ' . Arr::count($pending), $status->warnings, $status->errors);

        // One that a run is at, and that has no file here, is of a newer version of the code.
        $isLeft = $pending !== [] || Iter::any($status->migrations, static fn (MigrationStatus $migration): bool => $migration->standing === Standing::Running && $migration->file !== null);

        return match (true) {
            !$check, !$isLeft && $status->errors === [] => ExitCode::Done,
            $status->isBusy => ExitCode::Busy,
            $status->errors !== [] => ExitCode::Failed,
            default => ExitCode::Pending,
        };
    }

    /**
     * Says what a verb found: the errors last, beside the count and the next prompt.
     *
     * @param list<string> $warnings
     * @param list<string> $errors
     */
    private function found(string $count, array $warnings, array $errors): void
    {
        foreach ($warnings as $warning) {
            ($this->out)("warning: {$warning}\n\n");
        }

        foreach ($errors as $error) {
            ($this->out)("error: {$error}\n\n");
        }

        ($this->out)(Str::format("%s. Warnings: %d. Errors: %d.\n", $count, Arr::count($warnings), Arr::count($errors)));
    }

    /** Watches a run that is going on, or stops it. Either finds it by its lock. */
    private function reach(string $verb, Policy $policy, Database $database): ExitCode
    {
        $lock = new RunLock($database, $policy);

        if ($lock->isOff) {
            ($this->err)("A run is found by its lock, and in {$database->environment} it takes none: the policy file turns Rule::OneRun off.\n");

            return ExitCode::Failed;
        }

        if ($verb === 'cancel') {
            return new RunCancel($database, $lock, $this->out, $this->err, $this->pause)->stop();
        }

        new RunWatch($database, $lock, $this->out, $this->pause)->follow();

        return ExitCode::Done;
    }

    /** The database of the connection that was typed. */
    private static function database(Policy $policy, string $connection): Database
    {
        $names = $policy->connections();

        if ($names !== [] && !Arr::contains($names, $connection)) {
            throw new InvalidCommandException('--connection= has to say one of the connections in the policy file: ' . Str::join($names, ', ') . '.');
        }

        return new Database($policy->connection($connection), $policy);
    }

    /**
     * What was typed after a verb, when it is what the verb takes.
     *
     * @param key-of<self::VERBS> $verb
     * @param list<string>        $typed
     */
    private static function operand(string $verb, array $typed): string
    {
        $takes = self::VERBS[$verb][0];

        if ($takes !== null && $typed === []) {
            throw new InvalidCommandException("{$verb} needs a {$takes}.");
        }

        $extra = $takes === null ? $typed : Arr::slice($typed, 1);

        if ($extra !== []) {
            throw new InvalidCommandException("{$verb} does not take '{$extra[0]}'.");
        }

        return $typed[0] ?? '';
    }

    /**
     * The values of the options typed, when the verb has them all. One that takes no value has an empty one.
     *
     * @param key-of<self::VERBS> $verb
     * @param list<string>        $typed
     *
     * @return array<string, string>
     */
    private static function options(string $verb, array $typed): array
    {
        $takes = [...self::VERBS[$verb][1], '--config' => '<file>'];
        $options = [];

        foreach ($typed as $option) {
            [$name, $value] = [...Str::split($option, '=', 2), ''];

            if (!Arr::hasKey($takes, $name)) {
                throw new InvalidCommandException("{$verb} has no option {$name}.");
            }

            if ($takes[$name] === null && $option !== $name) {
                throw new InvalidCommandException("{$name} takes no value.");
            }

            if ($takes[$name] !== null && $value === '') {
                throw new InvalidCommandException("{$name} needs a value, as in {$name}={$takes[$name]}.");
            }

            if (Arr::hasKey($options, $name)) {
                throw new InvalidCommandException("{$name} is there twice.");
            }

            $options[$name] = $value;
        }

        return $options;
    }

    /**
     * A command to type next, with the options that it takes of the ones typed.
     *
     * @param key-of<self::VERBS> $verb
     * @param list<string>        $typed
     */
    private static function next(string $program, string $verb, array $typed): string
    {
        $takes = [...self::VERBS[$verb][1], '--config' => '<file>'];
        $options = Arr::filter($typed, static fn (string $option): bool => Arr::hasKey($takes, Str::before($option, '=')));

        return Str::join(Arr::map([$program, $verb, ...$options], self::quote(...)), ' ');
    }

    /** A word of a command as it has to be typed, such as a path with a space. */
    private static function quote(string $word): string
    {
        return Regex::matches('~^[\w./=-]+\z~', $word) ? $word : escapeshellarg($word);
    }

    /** @param key-of<self::VERBS> $verb */
    private static function usage(string $program, string $verb): string
    {
        [$operand, $options] = self::VERBS[$verb];
        $words = [$program, $verb, ...($operand === null ? [] : [$operand])];

        foreach ([...$options, '--config' => '<file>'] as $name => $value) {
            $words[] = $value === null ? "[{$name}]" : "[{$name}={$value}]";
        }

        return Str::join($words, ' ');
    }

    private static function help(string $program): string
    {
        $verbs = Arr::map(
            Arr::keys(self::VERBS),
            static fn (string $verb): string => self::usage($program, $verb) . "\n    " . self::VERBS[$verb][2] . "\n\n"
        );

        return Str::join($verbs) . "The policy file says where the migrations are, for which servers, and how to connect. It is migrations.php in the current folder, unless --config= says another. With -v, a failure to connect shows what the driver says of it, which can name the user and the server.\n";
    }
}
