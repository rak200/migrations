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
 * Records what a person says of a migration: that a database has it, or that it does not.
 *
 * That settles one that stopped halfway, and one that was applied or undone by hand. It runs no SQL of
 * the migration and does not look at what it changes, so what the person says has to be so.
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
     * What it would record of a migration, or null when the history says that already.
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
        if ($this->lock->holder() !== null) {
            throw $this->lock->busy(self::NOTHING);
        }

        return $this->find($version, $isApplied, $module);
    }

    /**
     * Records what {@see self::plan()} gave, as one attempt more, in which nothing ran.
     *
     * It writes nothing when the history says the same by then.
     *
     * @param Resolution $shown what a person saw, and said yes to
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
    public function record(Resolution $shown): void
    {
        $this->lock->take(self::NOTHING);

        try {
            // Again, since a person can have read it for minutes.
            $now = $this->find($shown->migration->version, $shown->isApplied, $shown->migration->module);

            if ($now === null) {
                return;
            }

            if (self::outline($now) !== self::outline($shown)) {
                throw new ChangedPlanException('What was shown is not so any more, so ' . self::NOTHING . '. Someone else settled it, a run was at it, or its file changed.');
            }

            $this->history->create();
            $this->retries->transaction(fn () => $this->write($now));
        } finally {
            $this->lock->release();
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

        $key = static fn (Attempt|MigrationFile $migration): string => "{$migration->version}/{$migration->module}";
        $is = static fn (Attempt|MigrationFile $migration): bool => $migration->version->value === $version->value && ($module === null || $migration->module === $module);
        $attempts = Arr::keyBy(Arr::filter($attempts, $is), $key);
        $found = [...$attempts, ...Arr::keyBy(Arr::filter($files, $is), $key)];

        // First the one of no module, which nothing else would name.
        $migration = $found["{$version}/"] ?? match (Arr::count($found)) {
            0 => throw new InvalidArgumentException('There is no migration ' . Printable::line($module === null ? "{$version}" : "{$module}/{$version}") . ', in the folders or in the history.'),
            1 => Arr::first($found),
            default => throw new InvalidArgumentException(
                "More than one migration has the version {$version}. Say the module too: " . Str::join(Arr::map($found, Printable::id(...)), ' or ') . '.'
            ),
        };
        $attempt = $attempts[$key($migration)] ?? null;

        return $isApplied ? $this->applied($migration, $attempt) : self::undone($migration, $attempt);
    }

    /** One that the database has, or null when the history says so. */
    private function applied(Attempt|MigrationFile $migration, ?Attempt $attempt): ?Resolution
    {
        if ($attempt?->isApplied() === true) {
            return null;
        }

        // What the file gives now, or the next run would find another SQL than what ran, and stop.
        $recorded = $migration instanceof Attempt
            ? $migration->recorded
            : RecordedMigration::fromPlan(new PlannedMigration($migration, $this->database->target));

        if ($this->history->lacksTablesOf($recorded)) {
            throw new RefusedException(Printable::name($migration) . " makes a table, and the database {$this->database->name} has none. So it does not have all of it.");
        }

        return new Resolution($migration, $attempt, true, $recorded);
    }

    /** One that the database does not have, or null when the history says so. */
    private static function undone(Attempt|MigrationFile $migration, ?Attempt $attempt): ?Resolution
    {
        return $attempt === null || !$attempt->isApplied() && !$attempt->isHalfway()
            ? null
            : new Resolution($migration, $attempt, false, $attempt->recorded);
    }

    /** Adds the attempt. In a transaction, nobody sees it before it ended. */
    private function write(Resolution $resolution): void
    {
        $attempt = $resolution->attempt;

        $id = $this->history->start(
            $resolution->migration,
            $resolution->isApplied ? Direction::Up : Direction::Down,
            // The run that it was part of, so that it stays in its place among the others.
            $attempt !== null && ($attempt->isApplied() || $attempt->isHalfway()) ? $attempt->batch : $this->history->nextBatch(),
            $resolution->recorded,
            // What undoes it goes with the SQL that it was recorded with.
            $resolution->recorded === $attempt?->recorded ? $attempt->downSql : null,
            [Attempt::RESOLVED]
        );

        $this->history->finish($id, 0, 0);
    }

    /**
     * What tells that something is still as it was shown.
     *
     * @return list<null|int|State|string>
     */
    private static function outline(Resolution $resolution): array
    {
        return [
            Printable::name($resolution->migration),
            $resolution->recorded->checksum,
            $resolution->attempt?->id,
            $resolution->attempt?->state,
            $resolution->attempt?->done,
        ];
    }
}
