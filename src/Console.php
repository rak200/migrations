<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use InvalidArgumentException;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Exception\ChangedPlanException;
use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\Exception\InvalidCommandException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\File;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;
use Throwable;

use function escapeshellarg;
use function getcwd;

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
        'migrate' => [null, ['--connection' => '<name>', '--dry-run' => null, '--lock-timeout' => '<limit>', '--allow-out-of-order' => '<versions>', '-v' => null], 'Applies the migrations that are pending. A person at a terminal is asked first, unless the policy file says that the environment is for development. With --dry-run, it prints their SQL and runs nothing. A statement waits for a lock as long as the policy file says, or --lock-timeout=, such as 10s or none. It exits 1 when something is wrong, and 4 when another session is in the way.'],
        'status' => [null, ['--connection' => '<name>', '--check' => null, '-v' => null], 'Says which migrations a database has, and which are pending. With --check, it exits 3 when some are, and 1 when something would stop a run.'],
        'watch' => [null, ['--connection' => '<name>', '-v' => null], 'Says what a run is doing on the server, and what it waits for, until it ends.'],
        'cancel' => [null, ['--connection' => '<name>', '-v' => null], 'Stops the run that is going on, and its statement on the server.'],
    ];

    /** The option of the `watch` that `migrate` starts beside it. The help leaves it out, since no person types it. */
    private const string BESIDE = '--beside';

    /**
     * Takes where to write, and where a person answers.
     *
     * @param Closure(string): void    $out     what a verb gives, such as SQL
     * @param Closure(string): void    $err     what went wrong, what to type next, and a question
     * @param null|Closure(): string   $read    gives the line that a person types, or null where there is no
     *                                          terminal, and so nobody to ask
     * @param list<string>             $command what starts this same command in another process, in the same
     *                                          folder, such as `[PHP_BINARY, 'bin/console']`. With none,
     *                                          `migrate` has no `watch` beside it
     * @param null|Closure(int): mixed $pause   lets some microseconds pass, in the place of `usleep()`
     */
    public function __construct(
        private Closure $out,
        private Closure $err,
        private ?Closure $read,
        private array $command = [],
        private ?Closure $pause = null
    ) {}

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
        } catch (BusyException $error) {
            ($this->err)("{$error->getMessage()}\n");
            $code = ExitCode::Busy;
        } catch (FailedMigrationException $error) {
            $isUndone = $error->state === State::Failed;
            $isLocked = $isUndone && Retries::gaveUp($error->getPrevious());

            ($this->err)("{$error->getMessage()}\n\n" . match (true) {
                $isLocked => "Another session has a lock that it needs. When that one ends, type this again:\n\n  ",
                $isUndone => "When it is corrected, type this again:\n\n  ",
                default => "This says what the history has of it:\n\n  ",
            } . self::next($program, $isUndone ? $verb : 'status', $options) . "\n");

            return $isLocked ? ExitCode::Busy : ExitCode::Failed;
        } catch (ChangedPlanException $error) {
            ($this->err)("{$error->getMessage()}\n\nThis shows what is pending now, and asks again:\n\n  " . self::next($program, $verb, $options) . "\n");

            return ExitCode::Failed;
        } catch (InvalidCommandException $error) {
            ($this->err)("{$error->getMessage()}\n\n  " . self::usage($program, $verb) . "\n");

            return ExitCode::Usage;
        } catch (InvalidMigrationException|InvalidPolicyException $error) {
            ($this->err)("{$error->getMessage()}\n\nWhen it is corrected, this checks every migration:\n\n  " . self::next($program, 'lint', $options) . "\n");

            return ExitCode::Failed;
        } catch (ConnectionException|HistoryException|InvalidRecordException|RefusedException|UnsupportedTargetException $error) {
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

        if ($code === ExitCode::Busy) {
            ($this->err)("\nThis says when the run ends:\n\n  " . self::next($program, 'watch', $options) . "\n");
        }

        return $code;
    }

    /** @param array<string, string> $options */
    private function verb(string $verb, string $operand, array $options): ExitCode
    {
        $options += ['--connection' => 'default', '--config' => 'migrations.php'];

        if (!File::isFile($options['--config'])) {
            throw new InvalidCommandException("There is no policy file {$options['--config']}. Type this at the project's root, or say where the file is with --config=.");
        }

        // Before the file is read, since it can go to another folder.
        $folder = getcwd();
        $policy = Policy::load($options['--config']);

        return match ($verb) {
            'make' => $this->make($policy, $operand, $options['--module'] ?? null),
            'sql' => $this->sql($policy, $options['--target'] ?? null),
            'lint' => $this->lint($policy),
            'migrate' => $this->migrate($policy, $options, $folder === false ? null : $folder),
            'status' => $this->status($policy, self::database($policy, $options['--connection']), Arr::hasKey($options, '--check')),
            default => Arr::hasKey($options, self::BESIDE)
                ? $this->beside($policy, $options['--connection'], $options[self::BESIDE])
                : $this->reach($verb, $policy, self::database($policy, $options['--connection'])),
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
        ($this->out)(Str::join(Arr::map($plan->migrations, static fn (PlannedMigration $migration): string => "-- {$migration->file->path}\n" . self::written($migration))));

        return ExitCode::Done;
    }

    private function lint(Policy $policy): ExitCode
    {
        $files = $policy->folders->migrations();
        $lint = new Lint($policy->targets, $files, $policy->off());
        $this->found('Migrations: ' . Arr::count($files), $lint->warnings, $lint->errors);

        return $lint->errors === [] ? ExitCode::Done : ExitCode::Failed;
    }

    /**
     * @param array<string, string> $options
     * @param null|string           $folder  where the command was typed
     */
    private function migrate(Policy $policy, array $options, ?string $folder): ExitCode
    {
        try {
            $limit = Arr::hasKey($options, '--lock-timeout') ? new LockTimeout($options['--lock-timeout']) : null;
            $late = Arr::map(
                Arr::hasKey($options, '--allow-out-of-order') ? Str::split($options['--allow-out-of-order'], ',') : [],
                static fn (string $version): Version => new Version($version)
            );
        } catch (InvalidArgumentException $error) {
            throw new InvalidCommandException($error->getMessage(), previous: $error);
        }

        $isDry = Arr::hasKey($options, '--dry-run');

        // Before this one connects. WatchProcess says why.
        $watch = $isDry || $this->command === [] ? null : WatchProcess::start([
            ...$this->command, 'watch', self::BESIDE . '=php://stdin', "--connection={$options['--connection']}", "--config={$options['--config']}",
        ], $folder);

        try {
            $database = self::database($policy, $options['--connection'], $limit);
            $pause = $this->pause;
            $runner = static fn (Closure $say): Runner => new Runner(
                $database,
                $policy,
                $say,
                $late,
                $pause === null ? null : static fn (int $seconds): mixed => $pause($seconds * 1_000_000)
            );

            // What it says is no SQL, and the SQL of a dry run can be saved to a file.
            return $isDry ? $this->show($runner($this->err)->plan(), $database) : $this->apply($policy, $database, $runner, $watch);
        } finally {
            $watch?->end();
        }
    }

    /** Prints the SQL of what is pending, and runs nothing. */
    private function show(Plan $plan, Database $database): ExitCode
    {
        $sql = Arr::map($plan->migrations, static fn (PlannedMigration $migration): string => "-- {$migration->file->path}, " . self::place($migration) . "\n" . self::written($migration));
        ($this->out)("-- {$database->name}, {$database->environment}\n\n" . Str::join($sql) . ($sql === [] ? "-- Nothing is pending.\n" : '-- Pending: ' . Arr::count($sql) . ". Nothing ran.\n"));

        return ExitCode::Done;
    }

    /**
     * Applies what is pending. In production, a person at a terminal says yes first.
     *
     * @param Closure(Closure(string): void): Runner $runner makes one that says what it does with that function
     */
    private function apply(Policy $policy, Database $database, Closure $runner, ?WatchProcess $watch): ExitCode
    {
        ($this->out)("{$database->name}, {$database->environment}\n\n");
        $shown = null;

        if ($this->read !== null && $policy->isProduction($database->environment)) {
            // Its warnings go where the question does. The other output can be a file.
            $shown = $runner($this->err)->plan();

            if ($shown->migrations !== [] && !$this->isConfirmed($shown, $database, $this->read)) {
                ($this->err)("Nobody said yes, so nothing ran.\n");

                return ExitCode::Failed;
            }
        }

        // With no lock, watch would find no run.
        $watch = new RunLock($database, $policy)->isOff ? null : $watch;
        $plan = $runner(function (string $text) use ($watch): void {
            // Before it has the lock, it says nothing but a warning when nothing is pending.
            $watch?->begin();
            ($this->out)($text);
        })->migrate($shown);
        ($this->out)($plan->migrations === [] ? "Nothing is pending.\n" : "\nApplied: " . Arr::count($plan->migrations) . ".\n");

        return ExitCode::Done;
    }

    /**
     * Shows what is pending, and asks whether to apply it. No option answers in the place of a person.
     *
     * @param Closure(): string $read
     */
    private function isConfirmed(Plan $plan, Database $database, Closure $read): bool
    {
        $list = Arr::map($plan->migrations, static fn (PlannedMigration $migration): string => '  ' . Printable::name($migration->file) . ', '
            . self::place($migration) . '. Statements: ' . Arr::count($migration->statements()) . ".\n");

        ($this->err)(Str::join($list) . "\nPending: " . Arr::count($list) . ". With --dry-run, it prints their SQL and runs nothing.\n\n"
            . "Apply them to {$database->name}, {$database->environment}? Type yes: ");
        $answer = $read();
        ($this->err)("\n");

        return Str::lower(Str::trim($answer)) === 'yes';
    }

    private function status(Policy $policy, Database $database, bool $check): ExitCode
    {
        $status = Status::of($database, $policy);

        ($this->out)("{$database->name}, {$database->environment}" . ($status->isBusy ? '. A run is going on, so this can change at any moment.' : '') . "\n\n");

        foreach ($status->migrations as $migration) {
            ($this->out)("{$migration}\n");
        }

        if ($status->migrations !== []) {
            ($this->out)("\n");
        }

        $this->found('Migrations: ' . Arr::count($status->migrations) . '. Pending: ' . Arr::count($status->pending()), $status->warnings, $status->errors);

        return match (true) {
            !$check, $status->isDone() => ExitCode::Done,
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

    /**
     * Says what the statements of the run beside it do, in the process that `migrate` starts for it.
     *
     * @param string $input the path of its input, which says when the run begins and when it is over
     */
    private function beside(Policy $policy, string $connection, string $input): ExitCode
    {
        // It does not connect before that. A person can take minutes to answer, or say no.
        $pause = WatchProcess::wait($input);

        try {
            if ($pause !== null) {
                $database = self::database($policy, $connection);
                new RunWatch($database, new RunLock($database, $policy), $this->out, $pause)->beside();
            }
        } catch (Throwable $error) {
            // The run goes on, and has nothing to do with it.
            ($this->out)("  Nothing says what a statement waits for, since watch failed: {$error->getMessage()}\n");
        }

        return ExitCode::Done;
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

    /** Where a migration runs, for a person. */
    private static function place(PlannedMigration $migration): string
    {
        return ($migration->inTransaction ? 'in' : 'outside') . ' a transaction';
    }

    /** The SQL of a migration, with its values in it. */
    private static function written(PlannedMigration $migration): string
    {
        return Str::join(Arr::map($migration->statements(), static fn (PreparedStatement $statement): string => "{$statement->toDebugSql()};\n")) . "\n";
    }

    /** The database of the connection that was typed. */
    private static function database(Policy $policy, string $connection, ?LockTimeout $limit = null): Database
    {
        $names = $policy->connections();

        if ($names !== [] && !Arr::contains($names, $connection)) {
            throw new InvalidCommandException('--connection= has to say one of the connections in the policy file: ' . Str::join($names, ', ') . '.');
        }

        return new Database($policy->connection($connection), $policy, $limit);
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
        $takes = [...self::VERBS[$verb][1], '--config' => '<file>', ...($verb === 'watch' ? [self::BESIDE => '<input>'] : [])];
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
        return Regex::matches('~^[\w./=,-]+\z~', $word) ? $word : escapeshellarg($word);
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
