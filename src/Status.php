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
     * @param Target              $target         the server, for the migrations that are pending
     * @param list<MigrationFile> $files          the migrations of the project
     * @param list<Attempt>       $attempts       the last attempt of each one, as {@see History::attempts()} gives them
     * @param list<Rule>          $off            the rules that are off in the environment
     * @param bool                $hasOlderTables whether the database has tables, and no history of what made them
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
        bool $hasOlderTables = false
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

            if ($attempt?->state === State::Running || $attempt?->state === State::Stopped) {
                $migrations[] = self::begun($file, $attempt, $isBusy, Arr::contains($off, Rule::OneRun));
            } elseif ($attempt?->isApplied() === true) {
                $migrations[] = self::ran($file, $attempt);
            } elseif ($file !== null) {
                $old = self::renamed($file, $gone);
                $gone = Arr::filter($gone, static fn (Attempt $attempt): bool => $attempt !== $old);
                $migrations[] = self::pending($file, $attempt, $old, $newest, $target, $off);
            }
        }

        $isPending = Iter::any($migrations, static fn (MigrationStatus $migration): bool => $migration->standing->isPending());
        $errors = $hasOlderTables && $isPending
            ? ['The database has tables, and no history of what made them, so nothing says which of these migrations it has already.']
            : [];

        foreach ($migrations as $migration) {
            if ($migration->error !== null) {
                $errors[] = $migration->error;
            }
        }

        $this->migrations = $migrations;
        $this->errors = $errors;
        $this->warnings = $gone === [] ? [] : [
            "These ran, and have no file here:\n\n"
            . Str::join(Arr::map($gone, static fn (Attempt $attempt): string => '  ' . self::name($attempt) . "\n"))
            . "\nEither this code is older than the database, or the files are gone, and a new database would not have what they did.",
        ];
    }

    /**
     * Reads what is on a database and in the folders of a project, and compares them.
     *
     * @throws ConnectionException       when the connection fails
     * @throws HistoryException          when the history cannot be read, or is not of this database
     * @throws InvalidMigrationException when the folders or the names of the files are not what they have to be
     */
    public static function of(Database $database, Policy $policy): self
    {
        $history = new History($database, $policy);
        $lock = new RunLock($database, $policy);
        $running = [];

        // A run writes how an attempt ended before it frees the lock. So one that is running, and is running
        // still when it is read again after no run was found, was cut short.
        do {
            $before = $running;
            $attempts = $history->attempts();
            $running = Arr::filter($attempts, static fn (Attempt $attempt): bool => $attempt->state === State::Running);
            $running = Arr::values(Arr::map($running, static fn (Attempt $attempt): int => $attempt->id));
            $isBusy = $lock->holder() !== null;
        } while (!$isBusy && $running !== $before);

        return new self(
            $database->target,
            $policy->folders->migrations(),
            $attempts,
            $policy->off($database->environment),
            $isBusy,
            $attempts === [] && new HistoryTable($database, $policy)->hasOlderTables()
        );
    }

    /**
     * One that began, and of which nothing says that all of it ran, or none.
     *
     * @param bool $isLockOff whether runs take no lock, so that nothing tells one that goes on from one cut short
     */
    private static function begun(?MigrationFile $file, Attempt $attempt, bool $isBusy, bool $isLockOff): MigrationStatus
    {
        $name = self::name($file ?? $attempt);

        if ($isBusy && $attempt->state === State::Running) {
            return new MigrationStatus(Standing::Running, $name, $file, $attempt);
        }

        [$how, $next] = $attempt->state === State::Running
            ? [($isLockOff ? ', or a run is at it still, which nothing tells with Rule::OneRun off' : '') . ': it began at ' . Dt::format($attempt->startedAt, 'Y-m-d H:i') . ' UTC, and nothing says that it ended', 'have run too']
            : [': it failed' . ($attempt->errorCode === null ? '' : ' with the error ' . Printable::line($attempt->errorCode)), 'have left something'];

        return new MigrationStatus(
            Standing::Stopped,
            $name,
            $file,
            $attempt,
            "{$name} stopped halfway{$how}. It ran {$attempt->done} of {$attempt->total} statements"
            . ($attempt->done < $attempt->total ? ", and the next one can {$next}" : '')
            . '. Until someone settles it, no migration runs.'
        );
    }

    /**
     * One that ran, which its file has to be the same as.
     *
     * @throws InvalidRecordException when what was recorded of it cannot be read
     */
    private static function ran(?MigrationFile $file, Attempt $attempt): MigrationStatus
    {
        $difference = $file === null ? null : $attempt->recorded->compare($file);

        [$standing, $error] = match (true) {
            $file === null => [Standing::Missing, null],
            $difference === null => [Standing::Applied, null],
            $difference->edited => [Standing::Edited, "{$difference}\n\nUndo the edit, and write the change in a new migration."],
            default => [Standing::Changed, (string) $difference],
        };

        return new MigrationStatus($standing, self::name($file ?? $attempt), $file, $attempt, $error);
    }

    /**
     * One that has not run.
     *
     * @param null|Attempt $old    the one that ran with the same SQL, and has no file
     * @param null|Attempt $newest the one with the latest version of all that ran
     * @param list<Rule>   $off
     */
    private static function pending(MigrationFile $file, ?Attempt $attempt, ?Attempt $old, ?Attempt $newest, Target $target, array $off): MigrationStatus
    {
        [$standing, $error] = match (true) {
            $old !== null => [Standing::Renamed, "{$file->path} gives the SQL of " . self::name($old) . ', which ran, and has no file any more. Under another name it would run again. Give the file that name back.'],
            $newest !== null && $file->version->value < $newest->version->value => [Standing::Late, "{$file->path} is late: " . self::name($newest) . ' ran already, and has a later version. If it ran on no database yet, give its file a version of now.'],
            default => [Standing::Pending, self::refusal($file, $target, $off)],
        };

        return new MigrationStatus($standing, self::name($file), $file, $attempt, $error);
    }

    /**
     * The one that ran with the SQL that a pending file gives, and has no file.
     *
     * @param array<Attempt> $gone the ones with no file
     */
    private static function renamed(MigrationFile $file, array $gone): ?Attempt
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
            if ($old->total > 0 && $old->recorded->checksum === $checksums[$server]) {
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

    /** Which one it is, for people, on one line. The history holds what anyone who can write there wrote. */
    private static function name(Attempt|MigrationFile $migration): string
    {
        return Printable::line(($migration->module === null ? '' : "{$migration->module}/") . "{$migration->version}_{$migration->name}");
    }
}
