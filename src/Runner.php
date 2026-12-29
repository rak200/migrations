<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use PDOException;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Migrations\Exception\ChangedPlanException;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;
use RuntimeException;
use Throwable;

use function hrtime;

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
    private const string BLOCKED = ' Until someone settles it with resolve, no migration runs.';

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

                foreach ($plan->migrations as $migration) {
                    $this->apply($migration, $batch);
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

    private function apply(PlannedMigration $migration, int $batch): void
    {
        $began = hrtime(true);
        $time = static fn (): int => (int) ((hrtime(true) - $began) / 1e6);
        $recorded = RecordedMigration::fromPlan($migration, $migration->reversal());
        $flags = Arr::map($this->late, static fn (Version $version): string => "--allow-out-of-order={$version}");
        $start = fn (string ...$more): int => $this->history->start($migration->file, Direction::Up, $batch, $recorded, [...$flags, ...Arr::values($more)]);

        ($this->say)(Printable::name($migration->file) . "\n");

        try {
            $this->database->set();
            // Asked again, since an earlier migration of this run can have made such a table.
            $isWhole = $migration->inTransaction && !$migration->mentions(TransactionlessTables::names($this->database));
        } catch (PDOException $error) {
            throw self::failure($migration, null, null, 'Nothing of it ran.', $error);
        }

        $isWhole ? $this->whole($migration, $start, $time) : $this->inParts($migration, $start, $time);
        ($this->say)('  Applied in ' . Str::format('%.1f', $time() / 1e3) . " s.\n");
    }

    /**
     * Applies a migration in one transaction, with its row of the history.
     *
     * @param Closure(string...): int $start adds the row, with some flags more, and gives its number
     * @param Closure(): int          $time  how long it has taken, in milliseconds
     */
    private function whole(PlannedMigration $migration, Closure $start, Closure $time): void
    {
        $at = null;

        try {
            $this->retries->transaction(function () use ($migration, $start, $time, &$at): void {
                $at = null;
                $id = $start();
                $statements = $migration->statements();

                foreach ($statements as $at => $statement) {
                    $this->database->execute($statement);
                }

                $at = null;
                $this->history->finish($id, Arr::count($statements), $time());
            });
        } catch (Throwable $error) {
            try {
                // A trigger can write to a table with no transactions that this user has no right to, and is not shown.
                $state = $this->retries->hasLeftRows() ? State::Stopped : State::Failed;
                $this->retries->transaction(fn () => $state === State::Stopped
                    ? $this->history->finish($start(Attempt::UNDONE), self::ran($migration, $at), $time(), $error, true)
                    : $this->history->finish($start(), 0, $time(), $error));
            } catch (Throwable) {
                $state = null;
            }

            throw self::failure($migration, $at, $state, match ($state) {
                State::Failed => 'It failed, and nothing of the migration is left.',
                State::Stopped => 'It failed, and rows that the migration wrote to a table with no transactions stay.' . self::BLOCKED,
                null => 'It failed or was cut short, and that could not be written to the history. Either all of the migration is there, or nothing.',
            }, $error);
        }
    }

    /**
     * How many statements of a migration ran before it failed.
     *
     * @param null|int $at the one that failed, counted from 0, or null when it was none of them
     */
    private static function ran(PlannedMigration $migration, ?int $at): int
    {
        return $at ?? Arr::count($migration->statements());
    }

    /**
     * Applies a migration one statement at a time, with its row of the history there first.
     *
     * @param Closure(): int $start adds the row, and gives its number
     * @param Closure(): int $time  how long it has taken, in milliseconds
     */
    private function inParts(PlannedMigration $migration, Closure $start, Closure $time): void
    {
        $statements = $migration->statements();
        $total = Arr::count($statements);
        $id = $this->write($migration, null, null, 'Nothing of it ran, since the history could not be written.', $start);

        foreach ($statements as $at => $statement) {
            try {
                $this->retries->statement($statement);

                // A procedure can do that. What comes after it would never be committed, the history included.
                if ($this->database->pdo->inTransaction()) {
                    throw new RuntimeException('It left a transaction open. It needs a COMMIT at its end.');
                }
            } catch (Throwable $error) {
                try {
                    $state = $at === 0 && $this->retries->leftNothing($statement) ? State::Failed : State::Stopped;
                    // Of a transaction that it left open, which the next one would commit.
                    $this->database->run('ROLLBACK');
                    $this->retries->transaction(fn () => $this->history->finish($id, $at, $time(), $error, $state === State::Stopped));
                } catch (Throwable) {
                    $state = State::Running;
                }

                throw self::failure($migration, $at, $state, match ($state) {
                    State::Failed => 'It failed, and nothing of the migration is left.',
                    State::Stopped => "It failed, and a part of the migration is there, or can be. Before this statement, {$at} of {$total} ran." . self::BLOCKED,
                    State::Running => 'It failed or was cut short, and that could not be written to the history.' . self::BLOCKED,
                }, $error);
            }

            $this->write($migration, $at, State::Running, 'It ran, and that could not be written to the history.' . self::BLOCKED, fn () => $this->history->advance($id, $at + 1));
        }

        $this->write($migration, null, State::Running, 'All of it ran, and that could not be written to the history.' . self::BLOCKED, fn () => $this->history->finish($id, $total, $time()));
    }

    /**
     * Writes to the history, by itself. When that fails, the run ends: what it would do next, nothing would tell.
     *
     * @template T
     *
     * @param Closure(): T $write
     *
     * @return T
     */
    private function write(PlannedMigration $migration, ?int $at, ?State $state, string $what, Closure $write): mixed
    {
        try {
            return $this->retries->transaction($write);
        } catch (Throwable $error) {
            throw self::failure($migration, $at, $state, $what, $error);
        }
    }

    /**
     * What to throw for a migration that failed.
     *
     * @param null|int $at the statement that it was at, counted from 0, or null when it was at none
     */
    private static function failure(PlannedMigration $migration, ?int $at, ?State $state, string $what, Throwable $error): FailedMigrationException
    {
        $where = $migration->file->path;
        $sql = '';

        if ($at !== null) {
            $steps = Arr::flatMap($migration->steps, static fn (PlannedStep $step, int $index): array => Arr::map($step->statements, static fn (): int => $index + 1));
            $where .= ", step {$steps[$at]}";
            // With no value in it, since the log of a deploy is no place for one.
            $sql = "\n\n  " . Str::replace(Printable::text(Str::trunc(Str::trim($migration->statements()[$at]->sql), 1000)), "\n", "\n  ");
        }

        return new FailedMigrationException("{$where}: {$what}{$sql}\n\n" . Printable::text($error->getMessage()), $state, $error);
    }
}
