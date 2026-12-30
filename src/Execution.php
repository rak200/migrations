<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use PDOException;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;
use RuntimeException;
use Throwable;

use function hrtime;

/**
 * One attempt to apply a migration, or to undo it: it runs the statements, and writes its row of the
 * {@see History}.
 *
 * Where the server can take back what they did, all of them run in one transaction, with that row. Elsewhere
 * the row is there before the first, and says after each one how far it got. A statement that can have run is
 * never run again.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Execution
{
    private const string BLOCKED = ' Until someone settles it with resolve, no migration runs.';

    /** The same, where `down` undoes the steps that ran. */
    private const string UNDOABLE = ' Until down undoes that part, or someone settles it with resolve, no migration runs.';

    /** Which one it is. One that is undone needs no file. */
    private Attempt|MigrationFile $migration;

    private RecordedMigration $recorded;

    /** @var list<list<PreparedStatement>> */
    private array $steps;

    /** @var list<PreparedStatement> the ones of every step */
    private array $statements;

    private bool $inTransaction;

    private bool $isUp;

    /**
     * Takes what to run. Nothing runs yet.
     *
     * @param int          $batch        the run that it is part of. For one that is undone, the one that applied it
     * @param list<string> $flags        as in {@see History::start()}
     * @param bool         $isProduction whether what ran of one that stops is there for a person to settle, and
     *                                   `down` does not undo it
     */
    public function __construct(
        private Database $database,
        private History $history,
        private Retries $retries,
        private PlannedMigration|PlannedReversal $planned,
        private int $batch,
        private array $flags = [],
        private bool $isProduction = true
    ) {
        $this->isUp = $planned instanceof PlannedMigration;

        [$this->migration, $this->recorded, $this->steps, $this->inTransaction] = $planned instanceof PlannedMigration
            ? [$planned->file, RecordedMigration::fromPlan($planned, $planned->reversal()), Arr::map($planned->steps, static fn (PlannedStep $step): array => $step->statements), $planned->inTransaction]
            : [$planned->attempt, $planned->attempt->recorded, $planned->reversal->steps, $planned->reversal->inTransaction];

        $this->statements = Arr::flatMap($this->steps, static fn (array $statements): array => $statements);
    }

    /**
     * Runs it to its end.
     *
     * @param Closure(string): void $say
     *
     * @throws FailedMigrationException when it fails, or its row cannot be written
     */
    public function run(Closure $say): void
    {
        $began = hrtime(true);
        $time = static fn (): int => (int) ((hrtime(true) - $began) / 1e6);

        $say(Printable::name($this->migration) . "\n");

        try {
            $this->database->set();
            // Asked again, since an earlier migration of this run can have made such a table.
            $isWhole = $this->inTransaction && !TransactionlessTables::areIn(TransactionlessTables::names($this->database), $this->statements);
        } catch (PDOException $error) {
            throw $this->failure(null, null, 'Nothing of it ran.', $error);
        }

        $isWhole ? $this->whole($time) : $this->inParts($time);
        $say(Str::format("  %s in %.1f s.\n", $this->isUp ? 'Applied' : 'Undone', $time() / 1e3));
    }

    /**
     * Runs all of it in one transaction, with its row of the history.
     *
     * @param Closure(): int $time how long it has taken, in milliseconds
     */
    private function whole(Closure $time): void
    {
        $at = null;

        try {
            $this->retries->transaction(function () use ($time, &$at): void {
                $at = null;
                $id = $this->start();

                foreach ($this->statements as $at => $statement) {
                    $this->database->execute($statement);
                }

                $at = null;
                $this->history->finish($id, Arr::count($this->statements), $time());
            });
        } catch (Throwable $error) {
            try {
                // A trigger can write to a table with no transactions that this user has no right to, and is not shown.
                $state = $this->retries->hasLeftRows() ? State::Stopped : State::Failed;
                $this->retries->transaction(fn () => $state === State::Stopped
                    ? $this->history->finish($this->start(Attempt::ROLLED_BACK), $this->ran($at), $time(), $error, true)
                    : $this->history->finish($this->start(), 0, $time(), $error));
            } catch (Throwable) {
                $state = null;
            }

            throw $this->failure($at, $state, match ($state) {
                State::Failed => $this->nothing(),
                State::Stopped => 'It failed, and rows that it wrote to a table with no transactions stay.' . self::BLOCKED,
                null => 'It failed or was cut short, and that could not be written to the history. Either all of the migration is there, or nothing.',
            }, $error);
        }
    }

    /**
     * Runs it one statement at a time, with its row of the history there first.
     *
     * @param Closure(): int $time how long it has taken, in milliseconds
     */
    private function inParts(Closure $time): void
    {
        $total = Arr::count($this->statements);
        $id = $this->write(null, null, 'Nothing of it ran, since the history could not be written.', fn (): int => $this->start());

        foreach ($this->statements as $at => $statement) {
            try {
                $this->retries->statement($statement);

                // A procedure can do that. What comes after it would never be committed, the history included.
                if ($this->database->pdo->inTransaction()) {
                    throw new RuntimeException('It left a transaction open. It needs a COMMIT at its end.');
                }
            } catch (Throwable $error) {
                $reversal = null;

                try {
                    $isClean = $this->retries->leftNothing($statement);
                    $state = $at === 0 && $isClean ? State::Failed : State::Stopped;
                    $reversal = $isClean ? $this->reversalBefore($at) : null;
                    // Of a transaction that it left open, which the next one would commit.
                    $this->database->run('ROLLBACK');
                    $this->retries->transaction(function () use ($id, $at, $time, $error, $state, $reversal): void {
                        if ($reversal !== null) {
                            $this->history->betweenSteps($id, $reversal, $this->flags);
                        }

                        $this->history->finish($id, $at, $time(), $error, $state === State::Stopped);
                    });
                } catch (Throwable) {
                    $state = State::Running;
                }

                $isUndoable = $state === State::Stopped && $reversal !== null && !$this->isProduction;

                throw $this->failure($at, $state, match ($state) {
                    State::Failed => $this->nothing(),
                    State::Stopped => 'It failed, and a part of the migration is there' . ($reversal === null ? ', or can be' : '') . ". Before this statement, {$at} of {$total} ran." . ($isUndoable ? self::UNDOABLE : self::BLOCKED),
                    State::Running => 'It failed or was cut short, and that could not be written to the history.' . self::BLOCKED,
                }, $error, $isUndoable);
            }

            $this->write($at, State::Running, 'It ran, and that could not be written to the history.' . self::BLOCKED, fn () => $this->history->advance($id, $at + 1));
        }

        $this->write(null, State::Running, 'All of it ran, and that could not be written to the history.' . self::BLOCKED, fn () => $this->history->finish($id, $total, $time()));
    }

    /**
     * What undoes the steps that ran before a statement that left nothing. Null when nothing does, when it is not
     * the first statement of its step, and when the migration was being undone.
     */
    private function reversalBefore(int $at): ?Reversal
    {
        if (!$this->planned instanceof PlannedMigration || $at === 0 || $this->step($at) === $this->step($at - 1)) {
            return null;
        }

        $reversal = $this->planned->reversalOf($this->step($at) - 1);

        return $reversal->reason === null ? $reversal : null;
    }

    /** The step that a statement is of, counted from 1. */
    private function step(int $at): int
    {
        return Arr::flatMap($this->steps, static fn (array $statements, int $index): array => Arr::map($statements, static fn (): int => $index + 1))[$at];
    }

    /**
     * How many statements ran before it failed.
     *
     * @param null|int $at the one that failed, counted from 0, or null when it was none of them
     */
    private function ran(?int $at): int
    {
        return $at ?? Arr::count($this->statements);
    }

    /** Adds its row of the history, and gives the number of that. */
    private function start(string ...$flags): int
    {
        return $this->history->start($this->migration, $this->isUp ? Direction::Up : Direction::Down, $this->batch, $this->recorded, [...$this->flags, ...Arr::values($flags)]);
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
    private function write(?int $at, ?State $state, string $what, Closure $write): mixed
    {
        try {
            return $this->retries->transaction($write);
        } catch (Throwable $error) {
            throw $this->failure($at, $state, $what, $error);
        }
    }

    /** What to say when it failed and changed nothing. */
    private function nothing(): string
    {
        return 'It failed, and ' . ($this->isUp ? 'nothing of the migration is left.' : 'nothing was undone.');
    }

    /**
     * What to throw when it failed.
     *
     * @param null|int $at         the statement that it was at, counted from 0, or null when it was at none
     * @param bool     $isUndoable whether `down` undoes what is there of it
     */
    private function failure(?int $at, ?State $state, string $what, Throwable $error, bool $isUndoable = false): FailedMigrationException
    {
        $where = $this->migration instanceof MigrationFile ? $this->migration->path : Printable::name($this->migration);
        $sql = '';

        if ($at !== null) {
            $where .= ", step {$this->step($at)}" . ($this->isUp ? '' : ' of what undoes it');
            // With no value in it, since the log of a deploy is no place for one.
            $sql = "\n\n  " . Str::replace(Printable::text(Str::trunc(Str::trim($this->statements[$at]->sql), 1000)), "\n", "\n  ");
        }

        return new FailedMigrationException("{$where}: {$what}{$sql}\n\n" . Printable::text($error->getMessage()), $this->migration, $state, $error, $isUndoable);
    }
}
