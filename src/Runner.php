<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Exception\ChangedPlanException;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;

/**
 * Applies the migrations that are pending to a database, one run at a time.
 *
 * Where the server can undo a migration, all of it runs in one transaction, with its row of the
 * {@see History}. Elsewhere the row is there before its first statement, and says after each one how far
 * it got. A statement that can have run is never run again.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Runner
{
    private History $history;

    private RunLock $lock;

    private Retries $retries;

    /** @var Closure(string): void */
    private Closure $say;

    /**
     * It asks the server nothing yet.
     *
     * @param Policy                     $policy the one that the {@see Database} was made with
     * @param null|Closure(string): void $say    where to say what it does
     * @param list<Version>              $late   the versions of the late migrations that it may apply
     * @param null|Closure(int): mixed   $pause  lets some seconds pass, before it tries again what waited for a lock
     */
    public function __construct(
        private Database $database,
        private Policy $policy,
        ?Closure $say = null,
        private array $late = [],
        ?Closure $pause = null
    ) {
        $say ??= static function (string $text): void {};
        $this->say = $say;
        $this->history = new History($database, $policy);
        $this->lock = new RunLock($database, $policy);
        // Not with $this in it, which would keep the connection open after the last use of this object.
        $this->retries = new Retries($database, static fn (string $text) => $say("  {$text}"), $pause);
    }

    /**
     * What it would apply now, with every statement. It has no migration when nothing is pending.
     *
     * Nothing runs, and nothing is written.
     *
     * @throws BusyException             while another run is going on, unless that one leaves nothing to do
     * @throws HistoryException          when the history cannot be read, or is not of this database
     * @throws InvalidMigrationException when the folders or the names of the files are not what they have to be
     * @throws InvalidRecordException    when what was recorded of one that ran cannot be read
     * @throws RefusedException          when something stops a run, as {@see Status::$errors} says
     */
    public function plan(): Plan
    {
        $status = Status::of($this->database, $this->policy, $this->late);

        if ($status->isBusy && !$status->isDone()) {
            throw $this->lock->busy();
        }

        return $this->planned($status);
    }

    /**
     * Applies what is pending, and gives it. With nothing pending, it writes nothing.
     *
     * @param null|Plan $shown what {@see Runner::plan()} gave, where a person saw it and said yes. Then nothing
     *                         else runs
     *
     * @throws BusyException             when another run is going on, unless that one leaves nothing to do
     * @throws ChangedPlanException      when what is pending is not what was shown any more
     * @throws FailedMigrationException  when one fails. The ones before it stay
     * @throws HistoryException          when the history cannot be read or made, or is not of this database
     * @throws InvalidMigrationException when the folders or the names of the files are not what they have to be
     * @throws InvalidRecordException    when what was recorded of one that ran cannot be read
     * @throws RefusedException          when something stops a run, as {@see Status::$errors} says
     */
    public function migrate(?Plan $shown = null): Plan
    {
        $status = Status::of($this->database, $this->policy, $this->late);

        // It takes no lock then, which would be in the way of a run that has something to do.
        if ($status->isDone()) {
            return $this->planned($status, $shown);
        }

        $this->lock->take();

        try {
            // Again, since another run can have ended after the first look, and minutes after what was shown.
            $plan = $this->planned(Status::of($this->database, $this->policy, $this->late, true), $shown);

            if ($plan->migrations !== []) {
                $this->history->create();
                $batch = $this->history->nextBatch();
                $flags = Arr::map($this->late, static fn (Version $version): string => "--allow-out-of-order={$version}");
                $isProduction = $this->policy->isProduction($this->database->environment);

                foreach ($plan->migrations as $migration) {
                    new Execution($this->database, $this->history, $this->retries, $migration, $batch, $flags, $isProduction)->run($this->say);
                }
            }

            return $plan;
        } finally {
            $this->lock->release();
        }
    }

    /**
     * The plan of what is pending, when nothing stops it.
     *
     * @param null|Plan $shown the one that a person said yes to, which was said with its warnings
     */
    private function planned(Status $status, ?Plan $shown = null): Plan
    {
        foreach ($shown === null ? $status->warnings : [] as $warning) {
            ($this->say)("warning: {$warning}\n\n");
        }

        if ($status->errors !== []) {
            throw new RefusedException("No migration runs:\n\n" . Str::join($status->errors, "\n\n"));
        }

        $files = $status->pending();
        $plan = new Plan(
            $this->database->target,
            $files,
            $this->policy->off($this->database->environment),
            $files === [] ? [] : TransactionlessTables::names($this->database)
        );

        // With nothing left to run, another run did what was asked for.
        if ($shown !== null && $files !== [] && self::outline($plan) !== self::outline($shown)) {
            throw new ChangedPlanException('What is pending is not what was shown any more, so nothing ran. Another run ended meanwhile, or a file changed.');
        }

        return $plan;
    }

    /**
     * What tells a plan from another: its migrations, their SQL, what undoes them, and whether each runs in a
     * transaction.
     *
     * @return list<array{string, string, null|string, bool}>
     */
    private static function outline(Plan $plan): array
    {
        return Arr::map($plan->migrations, static function (PlannedMigration $migration): array {
            $recorded = RecordedMigration::fromPlan($migration, $migration->reversal());

            return [$migration->file->path, $recorded->checksum, $recorded->downSql, $migration->inTransaction];
        });
    }
}
