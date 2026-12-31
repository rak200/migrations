<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\Utils\Arr;
use Rak200\Utils\Dt;
use Rak200\Utils\Iter;
use Rak200\Utils\Str;

/**
 * What a database has of the migrations of a project, and what keeps a run from applying the others.
 *
 * It compares the files with the last attempt of each migration. Nothing runs, and nothing is written.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Status
{
    /**
     * Every migration that has a file here or ran there, in the order of their versions.
     *
     * @var list<MigrationStatus>
     */
    public array $migrations;

    /**
     * Why no run goes on, once for each reason.
     *
     * @var list<string>
     */
    public array $errors;

    /**
     * What is not as it should be, and stops no run.
     *
     * @var list<string>
     */
    public array $warnings;

    /**
     * Compares the files with the attempts.
     *
     * @param Target              $target       the server, for the migrations that are pending
     * @param list<MigrationFile> $files        the migrations of the project
     * @param list<Attempt>       $attempts     the last attempt of each one, as {@see History::attempts()} gives them
     * @param list<Rule>          $off          the rules that are off in the environment
     * @param null|string         $doubt        why nothing says which of them the database has, as {@see History::doubt()} gives it
     * @param list<Version>       $late         the versions of the late ones that may run
     * @param bool                $isProduction whether the environment is not for development, where more can be
     *                                          undone
     * @param Acceptances         $accepted     the SQL that the project accepts in the place of what ran
     *
     * @throws InvalidRecordException when what was recorded of one that ran cannot be read
     */
    public function __construct(
        Target $target,
        array $files,
        array $attempts,
        array $off = [],
        /** Whether a run is going on, so that this can change at any moment. */
        public bool $isBusy = false,
        ?string $doubt = null,
        array $late = [],
        bool $isProduction = true,
        Acceptances $accepted = new Acceptances()
    ) {
        $key = static fn (Attempt|MigrationFile $migration): string => "{$migration->version}/{$migration->module}";
        $files = Arr::keyBy($files, $key);
        $attempts = Arr::keyBy($attempts, $key);
        $applied = Arr::sortKeys(Arr::filter($attempts, static fn (Attempt $attempt): bool => $attempt->isApplied()));
        $newest = Arr::lastOrNull($applied);
        $gone = Arr::filter($applied, static fn (Attempt $attempt, int|string $key): bool => !Arr::hasKey($files, $key));
        $migrations = [];

        foreach (Arr::keys(Arr::sortKeys([...$files, ...$attempts])) as $key) {
            $file = $files[$key] ?? null;
            $attempt = $attempts[$key] ?? null;

            if ($attempt?->isHalfway() === true) {
                $migrations[] = self::begun($file, $attempt, $isBusy, Arr::contains($off, Rule::OneRun), $isProduction);
            } elseif ($attempt?->isApplied() === true) {
                $migrations[] = self::ran($file, $attempt, $isProduction, $accepted);
            } elseif ($file !== null) {
                $old = self::renamed($file, $gone, $accepted);
                $gone = Arr::filter($gone, static fn (Attempt $attempt): bool => $attempt !== $old);
                $migrations[] = self::waiting($file, $attempt, $old, $newest, $late, $target, $off);
            }
        }

        $isPending = Iter::any($migrations, static fn (MigrationStatus $migration): bool => $migration->standing->isPending());
        $errors = $doubt !== null && $isPending ? [$doubt] : [];

        foreach ($migrations as $migration) {
            if ($migration->error !== null) {
                $errors[] = $migration->error;
            }
        }

        $this->migrations = $migrations;
        $this->errors = $errors;
        $this->warnings = $gone === [] ? [] : [
            "These ran, and have no file here:\n\n"
            . Str::join(Arr::map($gone, static fn (Attempt $attempt): string => '  ' . Printable::name($attempt) . "\n"))
            . "\nEither this code is older than the database, or the files are gone, and a new database would not have what they did.",
        ];
    }

    /**
     * Reads what is on a database and in the folders of a project, and compares them.
     *
     * @param list<Version> $late    the versions of the late migrations that may run
     * @param bool          $hasLock whether this session has the lock of a run, so that no other run is going on
     *
     * @throws ConnectionException       when the connection fails
     * @throws HistoryException          when the history cannot be read, or is not of this database
     * @throws InvalidMigrationException when the folders or the names of the files are not what they have to be
     */
    public static function of(Database $database, Policy $policy, array $late = [], bool $hasLock = false): self
    {
        $history = new History($database, $policy);
        $lock = new RunLock($database, $policy);
        $files = $policy->folders->migrations();
        $running = [];

        // A run writes how an attempt ended before it frees the lock. So one that is running, and is running
        // still when it is read again after no run was found, was cut short.
        do {
            $before = $running;
            $attempts = $history->attempts();
            $running = Arr::filter($attempts, static fn (Attempt $attempt): bool => $attempt->state === State::Running);
            $running = Arr::values(Arr::map($running, static fn (Attempt $attempt): int => $attempt->id));
            $isBusy = !$hasLock && $lock->holder() !== null;
        } while (!$isBusy && $running !== $before);

        return new self(
            $database->target,
            $files,
            $attempts,
            $policy->off($database->environment),
            $isBusy,
            $attempts === [] ? $history->doubt($files) : null,
            $late,
            $policy->isProduction($database->environment),
            $policy->accepted
        );
    }

    /**
     * The migrations that have not run, in the order they would.
     *
     * @return list<MigrationFile>
     */
    public function pending(): array
    {
        $files = [];

        foreach ($this->migrations as $migration) {
            if ($migration->standing->isPending() && $migration->file !== null) {
                $files[] = $migration->file;
            }
        }

        return $files;
    }

    /**
     * Whether the database has all that this code has, and nothing is wrong. A run can be at a migration
     * that has no file here, of a newer version of the code.
     */
    public function isDone(): bool
    {
        return $this->errors === [] && !Iter::any(
            $this->migrations,
            static fn (MigrationStatus $migration): bool => $migration->standing->isPending() || $migration->standing === Standing::Running && $migration->file !== null
        );
    }

    /**
     * What is left of a migration that stopped halfway, and that nothing runs because of it.
     *
     * @internal
     *
     * @param null|MigrationFile $file         its file, or null when it has none here
     * @param bool               $isLockOff    whether runs take no lock, so that nothing tells one that goes on
     *                                         from one cut short
     * @param bool               $isProduction whether `down` leaves what ran of it to a person
     */
    public static function halfway(Attempt $attempt, ?MigrationFile $file, bool $isLockOff, bool $isProduction = true): string
    {
        [$how, $next] = $attempt->state === State::Running
            ? [($isLockOff ? ', or a run is at it still, which nothing tells with Rule::OneRun off' : '') . ': it began at ' . Dt::format($attempt->startedAt, 'Y-m-d H:i') . ' UTC, and nothing says that it ended', 'can have run too']
            : [': it failed' . ($attempt->errorCode === null ? '' : ' with the error ' . Printable::line($attempt->errorCode)), $attempt->isBetweenSteps() ? 'left nothing' : 'can have left something'];

        $left = match (true) {
            Arr::contains($attempt->flags, Attempt::ROLLED_BACK) => ', and all was rolled back but for rows in a table with no transactions',
            $attempt->done < $attempt->total => ", and the next one {$next}",
            default => '',
        };

        return Printable::name($file ?? $attempt) . ' stopped halfway' . ($attempt->direction === Direction::Down ? ', while it was undone' : '')
            . "{$how}. It ran {$attempt->done} of {$attempt->total} statements{$left}. Until "
            . ($attempt->isBetweenSteps() && !$isProduction ? 'down undoes what is there of it, or ' : '') . 'someone settles it with resolve, no migration runs.';
    }

    /** One that began, and of which nothing says that all of it ran, or none. */
    private static function begun(?MigrationFile $file, Attempt $attempt, bool $isBusy, bool $isLockOff, bool $isProduction): MigrationStatus
    {
        $name = Printable::name($file ?? $attempt);

        return $isBusy && $attempt->state === State::Running
            ? new MigrationStatus(Standing::Running, $name, $file, $attempt)
            : new MigrationStatus(Standing::Stopped, $name, $file, $attempt, self::halfway($attempt, $file, $isLockOff, $isProduction));
    }

    /**
     * One that ran, which its file has to be the same as, or the project to accept what it gives.
     *
     * @throws InvalidRecordException when what was recorded of it cannot be read
     */
    private static function ran(?MigrationFile $file, Attempt $attempt, bool $isProduction, Acceptances $accepted): MigrationStatus
    {
        $difference = $file === null ? null : $attempt->recorded->compare($file);

        [$standing, $error] = match (true) {
            $file === null => [Standing::Missing, null],
            $difference === null, $accepted->has($difference) => [Standing::Applied, null],
            default => [$difference->edited ? Standing::Edited : Standing::Changed, "{$difference}\n\n" . self::wayOut($difference, $isProduction)],
        };

        return new MigrationStatus($standing, Printable::name($file ?? $attempt), $file, $attempt, $error, $difference);
    }

    /** What to do about a difference that nobody accepted. */
    private static function wayOut(Difference $difference, bool $isProduction): string
    {
        return match (true) {
            $difference->edited => 'Undo the edit, and write the change in a new migration.'
                . ($isProduction ? '' : ' Or undo the migration with down, and apply it again.')
                . ($difference->upgraded ? ' If the edit changes no SQL, such as a comment, undo it, type accept, and make it again.' : ''),
            !$difference->isAcceptable() => 'Correct that, or make the file of the migration give what ran, such as with a RawSql.',
            $difference->upgraded => 'If both do the same to a database, type accept --all in development, and deploy the file that it writes. If not, make the file of the migration give what ran, such as with a RawSql.',
            default => 'Undo what changed it. Or, if both do the same to a database, type accept ' . Printable::id($difference->file) . ' in development, and deploy the file that it writes.',
        };
    }

    /**
     * One that has not run.
     *
     * @param null|Attempt  $old    the one that ran with the same SQL, and has no file
     * @param null|Attempt  $newest the one with the latest version of all that ran
     * @param list<Version> $late   the versions of the late ones that may run
     * @param list<Rule>    $off
     */
    private static function waiting(MigrationFile $file, ?Attempt $attempt, ?Attempt $old, ?Attempt $newest, array $late, Target $target, array $off): MigrationStatus
    {
        $isLate = $newest !== null && $file->version->value < $newest->version->value;
        $isAllowed = Iter::any($late, static fn (Version $version): bool => $version->value === $file->version->value);

        [$standing, $error] = match (true) {
            $old !== null => [Standing::Renamed, "{$file->path} gives the SQL of " . Printable::name($old) . ', which ran, and has no file any more. Under another name it would run again. Give the file that name back. If the new one is meant, resolve takes --applied=' . Printable::id($file) . '.'],
            $isLate && !$isAllowed => [Standing::Late, "{$file->path} is late: " . Printable::name($newest) . " ran already, and has a later version. If it ran on no database yet, give its file a version of now. If it can run after that one, migrate takes --allow-out-of-order={$file->version}."],
            default => [$isLate ? Standing::Late : Standing::Pending, self::refusal($file, $target, $off)],
        };

        return new MigrationStatus($standing, Printable::name($file), $file, $attempt, $error);
    }

    /**
     * The one that ran with the SQL that a pending file gives, or with one that does the same, and has no file.
     *
     * @param array<Attempt> $gone the ones with no file
     */
    private static function renamed(MigrationFile $file, array $gone, Acceptances $accepted): ?Attempt
    {
        $checksums = [];

        foreach ($gone as $old) {
            $target = $old->recorded->target;
            $server = "{$target->engine->value} {$target->dialect->version}";

            // Once for each server, as there can be hundreds of them.
            if (!Arr::hasKey($checksums, $server)) {
                $checksums[$server] = self::checksum($file, $target);
            }

            // One with no statement is like any other such, and says nothing of which it was.
            if ($checksums[$server] !== null && $accepted->isSame($old->recorded->checksum, $checksums[$server]) && $old->recorded->statements() !== []) {
                return $old;
            }
        }

        return null;
    }

    /** The checksum of the SQL that a file gives for a server, or null when it cannot be rendered. */
    private static function checksum(MigrationFile $file, Target $target): ?string
    {
        try {
            return RecordedMigration::fromPlan(new PlannedMigration($file, $target))->checksum;
        } catch (InvalidMigrationException) {
            return null;
        }
    }

    /**
     * Why the plan refuses a migration, or null when it does not.
     *
     * @param list<Rule> $off
     */
    private static function refusal(MigrationFile $file, Target $target, array $off): ?string
    {
        try {
            new Plan($target, [$file], $off);
        } catch (InvalidMigrationException $error) {
            return $error->getMessage();
        }

        return null;
    }
}
