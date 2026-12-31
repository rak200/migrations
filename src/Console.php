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
use Rak200\Utils\Iter;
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
    /**
     * Each verb: what it takes, between brackets when it can be left out, the options that only it has, with
     * their values or null for none, and what it does.
     */
    private const array VERBS = [
        'make' => ['<name>', ['--module' => '<module>'], 'Writes a new migration, and prints its path.'],
        'sql' => [null, ['--target' => '<engine>'], 'Prints the SQL of every migration, for one of the servers: mariadb or pgsql.'],
        'lint' => [null, [], 'Checks every migration for every server, and warns of what is risky. It exits 1 for an error.'],
        'migrate' => [null, ['--connection' => '<name>', '--dry-run' => null, '--lock-timeout' => '<limit>', '--allow-out-of-order' => '<versions>', '-v' => null], 'Applies the migrations that are pending. A person at a terminal is asked first, unless the policy file says that the environment is for development. With --dry-run, it prints their SQL and runs nothing. A statement waits for a lock as long as the policy file says, or --lock-timeout=, such as 10s or none. It exits 1 when something is wrong, and 4 when another session is in the way.'],
        'down' => [null, ['--connection' => '<name>', '--to' => '<version|none>', '--batch' => null, '--dry-run' => null, '--lock-timeout' => '<limit>', '-v' => null], 'Undoes the last migration that was applied, with what was recorded then. With --batch, it undoes all that the last run applied, and with --to= all that was applied after a version, or everything with none. In an environment for development, it also undoes what ran of one that stopped between two steps. A person at a terminal is asked first. In production there has to be one, --to= has to say what stays, and nothing that can erase data is undone, unless the policy file turns that rule off. With --dry-run, it prints the SQL and runs nothing. --lock-timeout= and how it exits are as in migrate.'],
        'status' => [null, ['--connection' => '<name>', '--check' => null, '-v' => null], 'Says which migrations a database has, and which are pending. With --check, it exits 3 when some are, and 1 when something would stop a run.'],
        'resolve' => [null, ['--connection' => '<name>', '--applied' => '<version>', '--rolled-back' => '<version>', '-v' => null], 'Shows what ran of a migration that stopped halfway, and exits 1 when there is one. With --applied=, it records that the database has a migration, and with --rolled-back= that it does not. None of its SQL runs. In production, only a person at a terminal can say so.'],
        'baseline' => [null, ['--connection' => '<name>', '--to' => '<version|none>', '-v' => null], 'For a database that is older than its migrations. It records that the database has each one up to a version, or none of them, and lists them. None of their SQL runs. In production, only a person at a terminal can say so.'],
        'accept' => ['[<version>]', ['--all' => null, '--connection' => '<name>', '-v' => null], 'Shows each migration that ran and gives other SQL now, such as after a new release of rak200/sql-builder, and exits 1 when there is one. With a version, it accepts the new SQL of that one in the place of what ran. With --all, it accepts that of every one that ran with the SQL of another release. It says so in a file beside the policy file, which goes with the code to every database, and it changes none of them. It takes no migration that was edited. In production, it only shows them.'],
        'watch' => [null, ['--connection' => '<name>', '-v' => null], 'Says what a run is doing on the server, and what it waits for, until it ends.'],
        'cancel' => [null, ['--connection' => '<name>', '-v' => null], 'Stops the run that is going on, and its statement on the server.'],
    ];

    /** The option of the `watch` that a run starts beside it. The help leaves it out, since no person types it. */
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
     *                                          `migrate` and `down` have no `watch` beside them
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
        $operands = Arr::slice($words, 1);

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
            $code = $this->verb($program, $verb, self::operand($verb, $operands), $options);
        } catch (BusyException $error) {
            ($this->err)("{$error->getMessage()}\n");
            $code = ExitCode::Busy;
        } catch (FailedMigrationException $error) {
            $isLocked = $error->state === State::Failed && Retries::gaveUp($error->getPrevious());

            [$what, $next] = match (true) {
                $isLocked => ['Another session has a lock that it needs. When that one ends, type this again:', $verb],
                $error->state === State::Failed => ['When it is corrected, type this again:', $verb],
                $error->state === null => ['This says what the history has of it:', 'status'],
                $error->isUndoable => ['This undoes what is there of it:', 'down'],
                default => ['This shows what ran of it, and how to settle it:', 'resolve'],
            };
            ($this->err)("{$error->getMessage()}\n\n{$what}\n\n  " . self::next($program, $next, $options) . "\n");

            // To type it again runs the same, whatever its file has by now.
            if ($error->migration instanceof Attempt && $error->state === State::Failed && !$isLocked) {
                [$what, $more] = $error->migration->isBetweenSteps()
                    ? ['stopped. This shows it, and how to settle the migration by hand:', []]
                    : ['was applied. After you write or correct its down(), this records that one:', ['--applied=' . Printable::id($error->migration)]];
                ($this->err)("\nWhat ran was recorded when the migration {$what}\n\n  " . self::next($program, 'resolve', [...$options, ...$more]) . "\n");
            }

            return $isLocked ? ExitCode::Busy : ExitCode::Failed;
        } catch (ChangedPlanException $error) {
            ($this->err)("{$error->getMessage()}\n\nThis shows what there is now, and asks again:\n\n  " . self::next($program, $verb, $options) . "\n");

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
            } . self::next($program, $verb, [...$operands, ...$options, ...($said === null || $isSaid ? [] : ['-v'])]) . "\n");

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

    /**
     * @param key-of<self::VERBS> $verb
     * @param list<string>        $typed the options, as they were typed
     */
    private function verb(string $program, string $verb, string $operand, array $typed): ExitCode
    {
        $options = self::options($verb, $typed) + ['--connection' => 'default', '--config' => 'migrations.php'];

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
            'down' => $this->down($policy, $options, $folder === false ? null : $folder),
            'status' => $this->status($policy, self::database($policy, $options['--connection']), Arr::hasKey($options, '--check')),
            'resolve' => $this->resolve($program, $policy, $options, $typed),
            'baseline' => $this->baseline($policy, $options),
            'accept' => $this->accept($program, $policy, $options, $operand, $typed),
            default => Arr::hasKey($options, self::BESIDE)
                ? $this->beside($policy, $options['--connection'], $options[self::BESIDE])
                : $this->reach($verb, $policy, self::database($policy, $options['--connection'])),
        };
    }

    private function make(Policy $policy, string $name, ?string $module): ExitCode
    {
        $file = self::taken(static fn (): MigrationFile => $policy->folders->create($name, $module));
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
        ($this->out)(Str::join(Arr::map($plan->migrations, static fn (PlannedMigration $migration): string => "-- {$migration->file->path}\n" . self::written($migration->statements()))));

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
        $late = self::taken(static fn (): array => Arr::map(
            Arr::hasKey($options, '--allow-out-of-order') ? Str::split($options['--allow-out-of-order'], ',') : [],
            static fn (string $version): Version => new Version($version)
        ));

        return $this->watched($policy, $options, $folder, function (Database $database, Closure $say) use ($policy, $options, $late): ExitCode {
            $pause = $this->inSeconds();
            $runner = static fn (Closure $say): Runner => new Runner($database, $policy, $say, $late, $pause);

            // What it says is no SQL, and the SQL of a dry run can be saved to a file.
            return Arr::hasKey($options, '--dry-run') ? $this->show($runner($this->err)->plan(), $database) : $this->apply($policy, $database, $runner, $say);
        });
    }

    /**
     * @param array<string, string> $options
     * @param null|string           $folder  where the command was typed
     */
    private function down(Policy $policy, array $options, ?string $folder): ExitCode
    {
        $to = $options['--to'] ?? null;

        if ($to !== null && Arr::hasKey($options, '--batch')) {
            throw new InvalidCommandException('--to and --batch each say what to undo, so it takes one of them.');
        }

        $reach = match (true) {
            $to === 'none' => Reach::All,
            $to !== null => self::taken(static fn (): Version => new Version($to)),
            default => Arr::hasKey($options, '--batch') ? Reach::Batch : Reach::Last,
        };

        return $this->watched($policy, $options, $folder, function (Database $database, Closure $say) use ($policy, $options, $reach): ExitCode {
            $pause = $this->inSeconds();
            $reverter = static fn (Closure $say): Reverter => new Reverter($database, $policy, $say, $pause);

            if (Arr::hasKey($options, '--dry-run')) {
                $shown = self::taken(fn (): array => $reverter($this->err)->plan($reach));
                ($this->out)("-- {$database->name}, {$database->environment}\n\n" . self::reversals($shown)
                    . ($shown === [] ? "-- There is nothing to undo.\n" : '-- To undo: ' . Arr::count($shown) . ". Nothing ran.\n"));

                return ExitCode::Done;
            }

            // Typed again, such as after the connection was lost, any other would undo more.
            if ($policy->isProduction($database->environment) && !Arr::hasKey($options, '--to')) {
                throw new InvalidCommandException("The policy file does not say that {$database->environment} is for development, so down needs --to= there, with the version of the last migration that stays, or none.");
            }

            return $this->undo($policy, $database, $reverter, $reach, $say);
        });
    }

    /**
     * Undoes what a person at a terminal says yes to. Where there is none, development goes ahead, and
     * production does not.
     *
     * @param Closure(Closure(string): void): Reverter $reverter makes one that says what it does with that function
     * @param Closure(string): void                    $say
     */
    private function undo(Policy $policy, Database $database, Closure $reverter, Reach|Version $reach, Closure $say): ExitCode
    {
        ($this->out)("{$database->name}, {$database->environment}\n\n");
        $shown = null;

        if ($this->read !== null || $policy->isProduction($database->environment)) {
            // Its warnings go where the question does. The other output can be a file.
            $shown = self::taken(fn (): array => $reverter($this->err)->plan($reach));
            $question = self::reversals($shown) . 'To undo: ' . Arr::count($shown) . ".\n\nUndo them in {$database->name}, {$database->environment}?";

            if ($shown !== [] && !$this->isSaid($question, $database, 'nothing was undone')) {
                return ExitCode::Failed;
            }
        }

        $undone = self::taken(static fn (): array => $reverter($say)->undo($reach, $shown));
        ($this->out)($undone === [] ? "There is nothing to undo.\n" : "\nUndone: " . Arr::count($undone) . ".\n");

        return ExitCode::Done;
    }

    /**
     * Does something to a database, with a `watch` beside it that says what its statements wait for. Where
     * nothing runs, there is none.
     *
     * @param array<string, string>                              $options
     * @param null|string                                        $folder  where the command was typed
     * @param Closure(Database, Closure(string): void): ExitCode $work    takes the database too, and what a run
     *                                                                    says what it does with
     */
    private function watched(Policy $policy, array $options, ?string $folder, Closure $work): ExitCode
    {
        $limit = Arr::hasKey($options, '--lock-timeout') ? self::taken(static fn (): LockTimeout => new LockTimeout($options['--lock-timeout'])) : null;

        // Before this one connects. WatchProcess says why.
        $watch = Arr::hasKey($options, '--dry-run') || $this->command === [] ? null : WatchProcess::start([
            ...$this->command, 'watch', self::BESIDE . '=php://stdin', "--connection={$options['--connection']}", "--config={$options['--config']}",
        ], $folder);

        try {
            $database = self::database($policy, $options['--connection'], $limit);
            // With no lock, watch would find no run.
            $told = new RunLock($database, $policy)->isOff ? null : $watch;

            return $work($database, function (string $text) use ($told): void {
                // Before it has the lock, it says nothing but a warning when nothing is pending.
                $told?->begin();
                ($this->out)($text);
            });
        } finally {
            $watch?->end();
        }
    }

    /** Prints the SQL of what is pending, and runs nothing. */
    private function show(Plan $plan, Database $database): ExitCode
    {
        $sql = Arr::map($plan->migrations, static fn (PlannedMigration $migration): string => "-- {$migration->file->path}, " . self::place($migration->inTransaction) . "\n"
            . ($migration->reversal()->reason === null ? '' : '-- Nothing undoes it. ' . Printable::line($migration->reversal()->reason) . "\n")
            . self::written($migration->statements()));
        ($this->out)("-- {$database->name}, {$database->environment}\n\n" . Str::join($sql) . ($sql === [] ? "-- Nothing is pending.\n" : '-- Pending: ' . Arr::count($sql) . ". Nothing ran.\n"));

        return ExitCode::Done;
    }

    /**
     * Applies what is pending. In production, a person at a terminal says yes first.
     *
     * @param Closure(Closure(string): void): Runner $runner makes one that says what it does with that function
     * @param Closure(string): void                  $say
     */
    private function apply(Policy $policy, Database $database, Closure $runner, Closure $say): ExitCode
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

        $plan = $runner($say)->migrate($shown);
        ($this->out)($plan->migrations === [] ? "Nothing is pending.\n" : "\nApplied: " . Arr::count($plan->migrations) . ".\n");

        return ExitCode::Done;
    }

    /**
     * Shows what is pending, and asks whether to apply it.
     *
     * @param Closure(): string $read
     */
    private function isConfirmed(Plan $plan, Database $database, Closure $read): bool
    {
        $list = Arr::map($plan->migrations, static fn (PlannedMigration $migration): string => '  ' . Printable::name($migration->file) . ', '
            . self::place($migration->inTransaction) . '. Statements: ' . Arr::count($migration->statements()) . '.' . ($migration->reversal()->reason === null ? '' : ' Nothing undoes it.') . "\n");

        return $this->isYes(Str::join($list) . "\nPending: " . Arr::count($list) . ". With --dry-run, it prints their SQL and runs nothing.\n\n"
            . "Apply them to {$database->name}, {$database->environment}?", $read);
    }

    /**
     * Asks a question, and says whether the answer is yes.
     *
     * @param Closure(): string $read
     */
    private function isYes(string $question, Closure $read): bool
    {
        ($this->err)("{$question} Type yes: ");
        $answer = $read();
        ($this->err)("\n");

        return Str::lower(Str::trim($answer)) === 'yes';
    }

    private function status(Policy $policy, Database $database, bool $check): ExitCode
    {
        $status = Status::of($database, $policy);
        ($this->out)(self::heading($database, $status));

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
     * Shows what stopped halfway, or records what a person says of a migration.
     *
     * @param array<string, string> $options
     * @param list<string>          $typed   the same, as they were typed
     */
    private function resolve(string $program, Policy $policy, array $options, array $typed): ExitCode
    {
        $isApplied = Arr::hasKey($options, '--applied');
        $which = $options[$isApplied ? '--applied' : '--rolled-back'] ?? null;

        if ($isApplied && Arr::hasKey($options, '--rolled-back')) {
            throw new InvalidCommandException('--applied and --rolled-back say the opposite of each other, so it takes one of them.');
        }

        if ($which === null) {
            return $this->halfway($program, $policy, self::database($policy, $options['--connection']), $typed);
        }

        // As in blog/20261218101500, where a module has it.
        $module = Str::contains($which, '/') ? Str::before($which, '/') : null;
        $version = self::taken(static fn (): Version => new Version(Str::after($which, '/')));

        return $this->record($policy, $options, static fn (Resolver $resolver): ?Resolution => $resolver->plan($version, $isApplied, $module));
    }

    /**
     * Records which migrations a database has that is older than them.
     *
     * @param array<string, string> $options
     */
    private function baseline(Policy $policy, array $options): ExitCode
    {
        $to = $options['--to'] ?? throw new InvalidCommandException('baseline needs --to=, with the version of the last migration that the database has, or none.');
        $version = $to === 'none' ? null : self::taken(static fn (): Version => new Version($to));

        return $this->record($policy, $options, static fn (Resolver $resolver): ?Baseline => $resolver->baseline($version));
    }

    /**
     * Records what a person says of a database. In production, a person at a terminal says yes first.
     *
     * @param array<string, string>                         $options
     * @param Closure(Resolver): (null|Baseline|Resolution) $plan    gives what there is to record, or null when the
     *                                                               history says so already
     */
    private function record(Policy $policy, array $options, Closure $plan): ExitCode
    {
        $database = self::database($policy, $options['--connection']);
        $resolver = new Resolver($database, $policy, $this->out, $this->inSeconds());

        ($this->out)("{$database->name}, {$database->environment}\n\n");
        $shown = self::taken(static fn (): Baseline|Resolution|null => $plan($resolver));

        if ($shown === null) {
            ($this->out)("The history says that already, so there is nothing to record.\n");

            return ExitCode::Done;
        }

        if ($policy->isProduction($database->environment)) {
            $question = $shown instanceof Baseline
                ? self::lists($shown) . "Record that {$database->name}, {$database->environment}, " . self::share($shown) . '?'
                : self::question($shown, $database, new RunLock($database, $policy)->isOff);

            if (!$this->isSaid($question, $database, 'nothing was recorded')) {
                return ExitCode::Failed;
            }
        } elseif ($shown instanceof Baseline) {
            ($this->out)(self::lists($shown));
        }

        $resolver->record($shown);
        ($this->out)('Recorded: ' . match (true) {
            $shown instanceof Baseline => 'the database ' . self::share($shown) . '. None of their SQL ran.',
            $shown->isOnlyReversal() => 'what undoes ' . Printable::name($shown->migration) . '. None of its SQL ran.',
            default => 'the database ' . ($shown->isApplied ? 'has ' : 'does not have ') . Printable::name($shown->migration) . '. None of its SQL ran.',
        } . "\n");

        return ExitCode::Done;
    }

    /**
     * Shows each migration that stopped halfway, and what to type when a person knows what is there of it.
     *
     * @param list<string> $typed
     */
    private function halfway(string $program, Policy $policy, Database $database, array $typed): ExitCode
    {
        $status = Status::of($database, $policy);
        $isLockOff = new RunLock($database, $policy)->isOff;
        $isProduction = $policy->isProduction($database->environment);
        $code = $status->isBusy ? ExitCode::Busy : ExitCode::Done;
        ($this->out)('-- ' . self::heading($database, $status));

        foreach ($status->migrations as $migration) {
            if ($migration->standing !== Standing::Stopped || $migration->attempt === null) {
                continue;
            }

            if ($code === ExitCode::Failed) {
                ($this->err)("\n");
            }

            $code = ExitCode::Failed;
            $id = Printable::id($migration->attempt);
            $next = static fn (string $option): string => self::next($program, 'resolve', [...$typed, "{$option}={$id}"]);

            [$all, $nothing] = match (true) {
                $migration->attempt->direction === Direction::Up => ['after you finish it by hand', 'after you undo it by hand'],
                // It had stopped before, so all of it never was there.
                Arr::contains($migration->attempt->flags, Attempt::BETWEEN_STEPS) => ['after you finish it by hand', 'after you undo the rest by hand'],
                default => ['after you make again by hand what went', 'after you undo the rest by hand'],
            };

            // What to type is no SQL, and the rest can be saved to a file.
            ($this->out)(self::left($migration->attempt, $migration->file, $isLockOff));
            ($this->err)(($isProduction || !$migration->attempt->isBetweenSteps() ? '' : "To undo what is there of it:\n\n  " . self::next($program, 'down', $typed) . "\n\n")
                . "When the database has all of it, such as {$all}:\n\n  {$next('--applied')}\n\n"
                . "When it has nothing of it, such as {$nothing}:\n\n  {$next('--rolled-back')}\n");
        }

        if ($code !== ExitCode::Failed) {
            ($this->out)("-- Nothing stopped halfway.\n");
        }

        return $code;
    }

    /**
     * Shows each migration that gives other SQL than what ran, or accepts that of the one with a version, or of
     * every one that ran with the SQL of another release of rak200/sql-builder. It writes a file of the project,
     * and nothing on the database.
     *
     * @param array<string, string> $options
     * @param string                $which   the version, or nothing when none was typed
     * @param list<string>          $typed   the options, as they were typed
     */
    private function accept(string $program, Policy $policy, array $options, string $which, array $typed): ExitCode
    {
        $isAll = Arr::hasKey($options, '--all');

        if ($isAll && $which !== '') {
            throw new InvalidCommandException('accept takes the version of a migration or --all, and not both.');
        }

        $database = self::database($policy, $options['--connection']);
        $status = Status::of($database, $policy);
        $migrations = $which === '' ? $status->migrations : self::of($status, $which);
        $isProduction = $policy->isProduction($database->environment);
        $isShown = $isProduction || !$isAll && $which === '';
        $found = [];
        $errors = [];
        ($this->out)(self::heading($database, $status));

        foreach ($migrations as $migration) {
            $difference = $migration->difference;

            if ($difference === null || $migration->error === null) {
                // Where it stands says why there is nothing to accept of the one that was typed.
                ($this->out)($which === '' ? '' : "{$migration}\n\n");
            } elseif ($difference->isAcceptable() && (!$isAll || $difference->upgraded)) {
                ($this->out)("{$difference}\n\n");
                $found[] = $difference;
            } else {
                $errors[] = $migration->error;
            }
        }

        if (!$isShown && $found !== []) {
            $policy->accepted->with(...$found)->write();
        }

        // In production, what counts is that database alone.
        $warnings = $isProduction || $found !== [] || $errors !== [] ? [] : self::silence($status);
        $this->found(($isShown ? 'To accept: ' : 'Accepted: ') . Arr::count($found), $warnings, $errors);

        if ($found !== []) {
            [$say, $what] = match (true) {
                $isProduction => [$this->err, "The policy file does not say that {$database->environment} is for development, so nothing is accepted from here. Type accept in development, on a database that has the SQL that ran, and deploy the file that it writes:\n\n  {$policy->accepted->path}\n"],
                $isShown => [$this->err, "If the new SQL does the same to a database as what ran, this accepts it for every one:\n\n" . self::accepting($program, $found, $typed)],
                default => [$this->out, "This file says so, and goes with the code to every database:\n\n  {$policy->accepted->path}\n"],
            };
            $say("\n{$what}");
        }

        return $errors === [] && ($found === [] || !$isShown) ? ExitCode::Done : ExitCode::Failed;
    }

    /**
     * Whether a person at a terminal says yes, where there has to be one.
     *
     * @param string $so what did not happen when nobody does
     */
    private function isSaid(string $question, Database $database, string $so): bool
    {
        if ($this->read === null) {
            ($this->err)("The policy file does not say that {$database->environment} is for development, so a person has to say this at a terminal, and there is none here. " . Str::capitalize($so) . ".\n");

            return false;
        }

        $isYes = $this->isYes($question, $this->read);

        if (!$isYes) {
            ($this->err)("Nobody said yes, so {$so}.\n");
        }

        return $isYes;
    }

    /**
     * The SQL that undoes some migrations, each under a comment.
     *
     * @param list<PlannedReversal> $reversals
     */
    private static function reversals(array $reversals): string
    {
        return Str::join(Arr::map($reversals, static fn (PlannedReversal $planned): string => $planned->attempt->isBetweenSteps()
            ? self::undoing(Printable::name($planned->attempt) . ' stopped halfway', $planned->reversal, 'what is there of it')
            : self::undoing(Printable::name($planned->attempt), $planned->reversal)));
    }

    /**
     * What a person has to know of a migration, and what is going to be recorded of it.
     *
     * @param bool $isLockOff whether nothing tells if a run is at it still
     */
    private static function question(Resolution $resolution, Database $database, bool $isLockOff): string
    {
        if ($resolution->isOnlyReversal()) {
            return '-- ' . Printable::name($resolution->migration) . " is applied, and its file gives something else to undo it now.\n\n"
                . self::undoing('Recorded', $resolution->attempt->recorded->reversal())
                . self::undoing('By its file now', $resolution->recorded->reversal())
                . "Record what its file gives now, in {$database->name}, {$database->environment}?";
        }

        $file = $resolution->migration instanceof MigrationFile ? $resolution->migration : null;

        [$then, $what] = match (true) {
            $resolution->isApplied => ['After this, no run applies it.', $file === null ? 'all of it' : 'all that its file gives now'],
            $file !== null => ['After this, the next run applies all of it again, from the first statement.', 'nothing of it'],
            default => ['It has no file here, so no run applies it again.', 'nothing of it'],
        };

        return ($resolution->attempt?->isHalfway() === true
            ? self::left($resolution->attempt, $file, $isLockOff)
            : '-- ' . Printable::name($resolution->migration) . ($resolution->isApplied ? ' is not applied' : ' is applied') . ".\n\n"
                . self::section('This is its SQL:', $resolution->recorded->statements()))
            . "{$then} Record that {$database->name}, {$database->environment}, has {$what}?";
    }

    /** The migrations that a database has, as a person says, and the ones that it does not have. */
    private static function lists(Baseline $baseline): string
    {
        return self::named('The database has these, and no run applies them:', self::applied($baseline))
            . self::named('The database does not have these, and the next run applies them:', $baseline->pending);
    }

    /** How many of all the migrations a database has, as a person says. */
    private static function share(Baseline $baseline): string
    {
        $count = Arr::count(self::applied($baseline));

        return "has {$count} of " . ($count + Arr::count($baseline->pending)) . ' migrations';
    }

    /** @return list<Attempt|MigrationFile> the migrations that a database has, as a person says */
    private static function applied(Baseline $baseline): array
    {
        $applied = Arr::filter($baseline->resolutions, static fn (Resolution $resolution): bool => $resolution->isApplied);

        return Arr::values(Arr::map($applied, static fn (Resolution $resolution): Attempt|MigrationFile => $resolution->migration));
    }

    /**
     * The names of some migrations under a line, or nothing where there is none.
     *
     * @param list<Attempt|MigrationFile> $migrations
     */
    private static function named(string $title, array $migrations): string
    {
        return $migrations === [] ? '' : "{$title}\n\n" . Str::join(Arr::map($migrations, static fn (Attempt|MigrationFile $migration): string => '  ' . Printable::name($migration) . "\n")) . "\n";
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

    /**
     * What can be left of a migration that stopped halfway, as SQL with comments.
     *
     * @param null|MigrationFile $file      its file, which can give other SQL by now
     * @param bool               $isLockOff whether nothing tells if a run is at it still
     */
    private static function left(Attempt $attempt, ?MigrationFile $file, bool $isLockOff): string
    {
        $statements = $attempt->recorded->statements($attempt->direction);
        $difference = $file === null ? null : $attempt->recorded->compare($file);
        $failed = 'This failed, and ' . ($attempt->isBetweenSteps() ? 'left nothing:' : 'can have left something:');
        // While it was undone, that is what failed.
        $reversal = $attempt->isBetweenSteps() && $attempt->direction === Direction::Up ? $attempt->recorded->reversal() : null;

        [$how, $doubt] = match (true) {
            $attempt->state === State::Running => [$isLockOff ? 'nothing says how it ended, or whether a run is at it still' : 'nothing says how it ended', 'This can have run too, or a part of it:'],
            $attempt->errorCode === null => ['it failed', $failed],
            default => ['it failed with the error ' . Printable::line($attempt->errorCode), $failed],
        };

        // In a transaction, each of those that ran can have left rows, and nothing else.
        [$ran, $doubt] = Arr::contains($attempt->flags, Attempt::ROLLED_BACK)
            ? [0, 'This was rolled back, but for rows in a table with no transactions:']
            : [$attempt->done, $doubt];

        return '-- ' . Printable::name($attempt) . ' stopped halfway' . ($attempt->direction === Direction::Down ? ', while it was undone' : '') . ": {$how}.\n\n"
            . self::section('This ran:', Arr::slice($statements, 0, $ran))
            . self::section($doubt, Arr::slice($statements, $ran, $attempt->done + 1 - $ran))
            . self::section('This did not run:', Arr::slice($statements, $attempt->done + 1))
            . ($reversal === null ? '' : self::section('This undoes what ran' . ($reversal->erases ? ', and can erase data' : '') . ':', $reversal->statements()))
            . match (true) {
                $difference === null => '',
                $difference->error !== null => "-- Its file gives no SQL now, and lint says why.\n\n",
                default => self::section('Its file does not give this any more:', $difference->ran) . self::section('Its file gives this now:', $difference->now),
            };
    }

    /**
     * What undoes a migration, as SQL with a comment.
     *
     * @param string $by   what says so
     * @param string $what how much of the migration
     */
    private static function undoing(string $by, ?Reversal $reversal, string $what = 'it'): string
    {
        $statements = $reversal?->statements() ?? [];

        return $reversal !== null && $statements !== []
            ? self::section("{$by}: this undoes {$what}, " . self::place($reversal->inTransaction) . ($reversal->erases ? ', and can erase data' : '') . '.', $statements)
            : "-- {$by}: " . ($reversal === null ? 'nothing undoes it' : 'there is nothing to undo') . ".\n\n";
    }

    /**
     * SQL that was recorded, under a comment, or nothing where there is none.
     *
     * @param list<PreparedStatement> $statements
     */
    private static function section(string $title, array $statements): string
    {
        return $statements === [] ? '' : "-- {$title}\n" . Printable::text(self::written($statements));
    }

    /**
     * What to type to accept some differences: all at once those of another release of rak200/sql-builder, and
     * each of the others by its version.
     *
     * @param non-empty-list<Difference> $found
     * @param list<string>               $typed
     */
    private static function accepting(string $program, array $found, array $typed): string
    {
        $words = Arr::map($found, static fn (Difference $difference): string => $difference->upgraded ? '--all' : Printable::id($difference->file));

        return Str::join(Arr::map(Arr::unique($words), static fn (string $word): string => '  ' . self::next($program, 'accept', [$word, ...$typed]) . "\n"));
    }

    /**
     * Says so when nothing differs, and nothing could: one release of rak200/sql-builder wrote all that ran.
     *
     * @return list<string>
     */
    private static function silence(Status $status): array
    {
        $release = RecordedSql::release();
        $isOther = Iter::any($status->migrations, static fn (MigrationStatus $migration): bool => $migration->attempt?->isApplied() === true && $migration->attempt->recorded->release !== $release);

        return $isOther ? [] : ["No other release of rak200/sql-builder than {$release}, which is installed, wrote what ran here. So this says nothing of a database that has the SQL of another."];
    }

    /**
     * The migrations with the version that was typed. As in blog/20261218101500, it can have the module too, and
     * without it that is the one of each module.
     *
     * @return non-empty-array<MigrationStatus>
     */
    private static function of(Status $status, string $which): array
    {
        $found = Arr::filter($status->migrations, static fn (MigrationStatus $migration): bool => Iter::any(
            [$migration->file, $migration->attempt],
            static fn (Attempt|MigrationFile|null $one): bool => $one !== null && ($which === Printable::id($one) || $which === "{$one->version}")
        ));

        return $found === [] ? throw new InvalidCommandException('There is no migration ' . Printable::line($which) . ', in the folders or in the history.') : $found;
    }

    /** The first line of what a verb says of a database. */
    private static function heading(Database $database, Status $status): string
    {
        return "{$database->name}, {$database->environment}" . ($status->isBusy ? '. A run is going on, so this can change at any moment.' : '') . "\n\n";
    }

    /** Where some SQL runs, for a person. */
    private static function place(bool $inTransaction): string
    {
        return ($inTransaction ? 'in' : 'outside') . ' a transaction';
    }

    /**
     * The SQL of a migration, with its values in it.
     *
     * @param list<PreparedStatement> $statements
     */
    private static function written(array $statements): string
    {
        return Str::join(Arr::map($statements, static fn (PreparedStatement $statement): string => "{$statement->toDebugSql()};\n")) . "\n";
    }

    /**
     * Something made of what was typed, or the error of a command typed wrong.
     *
     * @template T
     *
     * @param Closure(): T $make
     *
     * @return T
     */
    private static function taken(Closure $make): mixed
    {
        try {
            return $make();
        } catch (InvalidArgumentException $error) {
            throw new InvalidCommandException($error->getMessage(), previous: $error);
        }
    }

    /** @return null|Closure(int): mixed what lets some seconds pass, or null for `sleep()` */
    private function inSeconds(): ?Closure
    {
        $pause = $this->pause;

        return $pause === null ? null : static fn (int $seconds): mixed => $pause($seconds * 1_000_000);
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

        if ($takes !== null && $typed === [] && !Str::startsWith($takes, '[')) {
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
     * A command to type next, with what it takes of what was typed.
     *
     * @param key-of<self::VERBS> $verb
     * @param list<string>        $typed the options, and before them what the verb itself takes
     */
    private static function next(string $program, string $verb, array $typed): string
    {
        [$operand, $options] = self::VERBS[$verb];
        $options = [...$options, '--config' => '<file>'];
        $words = Arr::filter($typed, static fn (string $word): bool => Str::startsWith($word, '-') ? Arr::hasKey($options, Str::before($word, '=')) : $operand !== null);

        return Str::join(Arr::map([$program, $verb, ...$words], self::quote(...)), ' ');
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
            $word = $value === null ? $name : "{$name}={$value}";
            // No other option has to be there.
            $words[] = "{$verb} {$name}" === 'baseline --to' ? $word : "[{$word}]";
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
