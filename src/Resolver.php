<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use InvalidArgumentException;
use PDOException;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Exception\ChangedPlanException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;

/**
 * Records what a person says of a migration: that a database has it, or that it does not. That settles one
 * that stopped halfway, and one that was applied or undone by hand.
 *
 * For a database that is older than its migrations, it records which ones it has.
 *
 * It runs no SQL of a migration and does not look at what it changes, so what the person says has to be so.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Resolver
{
    private const string NOTHING = 'nothing was recorded';

    private History $history;

    private RunLock $lock;

    private Retries $retries;

    /**
     * It asks the server nothing yet.
     *
     * @param Policy                     $policy the one that the {@see Database} was made with
     * @param null|Closure(string): void $say    where to say that another session has a lock on the history
     * @param null|Closure(int): mixed   $pause  lets some seconds pass, before it tries again what waited for it
     */
    public function __construct(
        private Database $database,
        private Policy $policy,
        ?Closure $say = null,
        ?Closure $pause = null
    ) {
        $this->history = new History($database, $policy);
        $this->lock = new RunLock($database, $policy);
        $this->retries = new Retries($database, $say ?? static function (string $text): void {}, $pause);
    }

    /**
     * What it would record of a migration, or null when the history says that already. Of one that is applied,
     * that can be what undoes it, when its file gives something else for that now.
     *
     * Nothing is written.
     *
     * @param bool        $isApplied whether the database has all of the migration. When not, it has nothing of it
     * @param null|string $module    its module, where more than one has that version
     *
     * @throws BusyException             while a run is going on
     * @throws HistoryException          when the history cannot be read, or is not of this database
     * @throws InvalidArgumentException  when there is no such migration, or more than one
     * @throws InvalidMigrationException when its file cannot be rendered, or the folders or the names of the
     *                                   files are not what they have to be
     * @throws InvalidRecordException    when what was recorded of it cannot be read
     * @throws RefusedException          when the database has tables and no history, or lacks what the migration
     *                                   makes
     */
    public function plan(Version $version, bool $isApplied, ?string $module = null): ?Resolution
    {
        $this->refuseRun();

        return $this->find($version, $isApplied, $module);
    }

    /**
     * What it would record of a database that is older than its migrations: that it has every one up to a
     * version, in any module, and none of the later ones. Null when the history says that already.
     *
     * Nothing is written.
     *
     * @param null|Version $to the version of the last one that the database has, or null when it has none
     *
     * @throws BusyException             while a run is going on
     * @throws HistoryException          when the history cannot be read, or is not of this database
     * @throws InvalidArgumentException  when no file has that version, or there is none at all
     * @throws InvalidMigrationException when one of those files cannot be rendered, or the folders or the
     *                                   names of the files are not what they have to be
     * @throws InvalidRecordException    when what was recorded of one that ran cannot be read
     * @throws RefusedException          when the history says of one that the database has it, or that it
     *                                   stopped halfway, or when the database lacks what they make
     */
    public function baseline(?Version $to): ?Baseline
    {
        $this->refuseRun();

        return $this->upTo($to);
    }

    /**
     * Records what {@see self::plan()} or {@see self::baseline()} gave, as one attempt more of each
     * migration, in which nothing ran.
     *
     * It writes nothing when the history says the same by then.
     *
     * @param Baseline|Resolution $shown what a person saw, and said yes to
     *
     * @throws BusyException             while a run is going on
     * @throws ChangedPlanException      when that is not how it is any more
     * @throws HistoryException          when the history cannot be read or made, or is not of this database
     * @throws InvalidArgumentException  when there is no such migration any more
     * @throws InvalidMigrationException as in {@see self::plan()}
     * @throws InvalidRecordException    as there
     * @throws PDOException              when the server refuses. Nothing was recorded then
     * @throws RefusedException          as in {@see self::plan()}
     */
    public function record(Baseline|Resolution $shown): void
    {
        $this->lock->take(self::NOTHING);

        try {
            // Again, since a person can have read it for minutes.
            $now = $shown instanceof Baseline
                ? $this->upTo($shown->to)
                : $this->find($shown->migration->version, $shown->isApplied, $shown->migration->module);

            if ($now === null) {
                return;
            }

            if (self::outline($now) !== self::outline($shown)) {
                throw new ChangedPlanException('What was shown is not so any more, so ' . self::NOTHING . '. Someone else settled it, a run was at it, or a file changed.');
            }

            $this->history->create();
            $this->retries->transaction(fn () => $this->write($now));
        } finally {
            $this->lock->release();
        }
    }

    private function refuseRun(): void
    {
        if ($this->lock->holder() !== null) {
            throw $this->lock->busy(self::NOTHING);
        }
    }

    private function find(Version $version, bool $isApplied, ?string $module): ?Resolution
    {
        $files = $this->policy->folders->migrations();
        $attempts = $this->history->attempts();
        $doubt = $attempts === [] ? $this->history->doubt($files) : null;

        // With one of them in the history, the others would look as if they never ran.
        if ($doubt !== null) {
            throw new RefusedException($doubt);
        }

        $is = static fn (Attempt|MigrationFile $migration): bool => $migration->version->value === $version->value && ($module === null || $migration->module === $module);
        $attempts = Arr::keyBy(Arr::filter($attempts, $is), self::key(...));
        $found = [...$attempts, ...Arr::keyBy(Arr::filter($files, $is), self::key(...))];

        // First the one of no module, which nothing else would name.
        $migration = $found["{$version}/"] ?? match (Arr::count($found)) {
            0 => throw new InvalidArgumentException('There is no migration ' . Printable::line($module === null ? "{$version}" : "{$module}/{$version}") . ', in the folders or in the history.'),
            1 => Arr::first($found),
            default => throw new InvalidArgumentException(
                "More than one migration has the version {$version}. Say the module too: " . Str::join(Arr::map($found, Printable::id(...)), ' or ') . '.'
            ),
        };
        $attempt = $attempts[self::key($migration)] ?? null;

        if (!$isApplied) {
            return $attempt === null || !self::isThere($attempt) ? null : new Resolution($migration, $attempt, false, self::whole($attempt));
        }

        if ($attempt?->isApplied() === true) {
            // After baseline, the tables are older than the migration, and nothing may drop them.
            $recorded = $migration instanceof Attempt || Arr::contains($attempt->flags, Attempt::BASELINED)
                ? null
                : $attempt->recorded->renewed($migration, $this->database->target, $this->isStrict(), $this->policy->accepted);

            return $recorded === null ? null : new Resolution($migration, $attempt, true, $recorded);
        }

        $recorded = $this->recorded($migration);

        if ($this->history->lacksTablesOf($recorded)) {
            throw new RefusedException(Printable::name($migration) . " makes a table, and the database {$this->database->name} has none. So it does not have all of it.");
        }

        return new Resolution($migration, $attempt, true, $recorded);
    }

    private function upTo(?Version $to): ?Baseline
    {
        $files = $this->policy->folders->migrations();
        $attempts = Arr::keyBy($this->history->attempts(), self::key(...));
        [$older, $pending] = Arr::partition($files, static fn (MigrationFile $file): bool => $to !== null && $file->version->value <= $to->value);

        // One typed wrong can be later than all of them, and then each would be recorded.
        if ($files === [] || $to !== null && Arr::lastOrNull($older)?->version->value !== $to->value) {
            throw new InvalidArgumentException('There is no migration ' . ($to === null ? '' : "{$to} ") . 'in the folders.');
        }

        $known = Arr::lastOrNull(Arr::filter($attempts, self::isThere(...)));
        $new = $to === null ? $files : Arr::values(Arr::filter($older, static fn (MigrationFile $file): bool => ($attempts[self::key($file)] ?? null)?->isApplied() !== true));

        // Any row says that it has none, such as that of one that failed. Only a history without one says nothing.
        if ($new === [] || $to === null && $known === null && $attempts !== []) {
            return null;
        }

        if ($known !== null) {
            throw new RefusedException($known->isApplied()
                ? 'The history says already that the database has ' . Printable::name($known) . ', and baseline is only for one that says nothing. resolve takes each migration by itself, with --applied= or --rolled-back=.'
                : Printable::name($known) . ' stopped halfway, so resolve has to settle it first.');
        }

        $resolutions = Arr::map($new, fn (MigrationFile $file): Resolution => new Resolution(
            $file,
            $attempts[self::key($file)] ?? null,
            $to !== null,
            // With nothing to undo it, since that would drop what is older than the migration.
            RecordedMigration::fromPlan(new PlannedMigration($file, $this->database->target))
        ));

        if ($to !== null && $this->history->lacksTablesOf(...Arr::map($resolutions, static fn (Resolution $resolution): RecordedMigration => $resolution->recorded))) {
            throw new RefusedException("The migrations up to {$to} make a table, and the database {$this->database->name} has none. So it does not have all of them.");
        }

        return new Baseline($to, $resolutions, $pending);
    }

    /** What its file gives now, or the next run would find another SQL than what ran, and stop. */
    private function recorded(Attempt|MigrationFile $migration): RecordedMigration
    {
        if ($migration instanceof Attempt) {
            return self::whole($migration);
        }

        $planned = new PlannedMigration($migration, $this->database->target, isStrict: $this->isStrict());

        return RecordedMigration::fromPlan($planned, $planned->reversal());
    }

    /** What was recorded of all of a migration. What undoes only the steps of it that ran is no part of that. */
    private static function whole(Attempt $attempt): RecordedMigration
    {
        $recorded = $attempt->recorded;

        return Arr::contains($attempt->flags, Attempt::BETWEEN_STEPS)
            ? new RecordedMigration($recorded->target, $recorded->checksum, $recorded->fileChecksum, $recorded->sql, release: $recorded->release)
            : $recorded;
    }

    /** Whether the server refuses a value that does not fit, which is a part of what can erase data. */
    private function isStrict(): bool
    {
        return !Arr::contains($this->policy->off($this->database->environment), Rule::StrictMode);
    }

    /** Adds the attempts. In a transaction, nobody sees one before all of them ended. */
    private function write(Baseline|Resolution $now): void
    {
        [$resolutions, $flag] = $now instanceof Baseline ? [$now->resolutions, Attempt::BASELINED] : [[$now], Attempt::RESOLVED];
        $next = $this->history->nextBatch();

        foreach ($resolutions as $resolution) {
            $attempt = $resolution->attempt;

            $id = $this->history->start(
                $resolution->migration,
                $resolution->isApplied ? Direction::Up : Direction::Down,
                // The run that it was part of, so that it stays in its place among the others.
                $attempt !== null && self::isThere($attempt) ? $attempt->batch : $next,
                $resolution->recorded,
                [$flag]
            );

            $this->history->finish($id, 0, 0);
        }
    }

    /**
     * What tells that something is still as it was shown.
     *
     * @return list<mixed>
     */
    private static function outline(Baseline|Resolution $shown): array
    {
        return $shown instanceof Baseline ? Arr::map($shown->resolutions, self::outline(...)) : [
            Printable::name($shown->migration),
            $shown->recorded->checksum,
            $shown->recorded->downSql,
            $shown->attempt?->id,
            $shown->attempt?->state,
            $shown->attempt?->done,
        ];
    }

    /** What tells a migration from the others. */
    private static function key(Attempt|MigrationFile $migration): string
    {
        return "{$migration->version}/{$migration->module}";
    }

    /** Whether the history says that the database has a migration, or can have a part of it. */
    private static function isThere(Attempt $attempt): bool
    {
        return $attempt->isApplied() || $attempt->isHalfway();
    }
}
