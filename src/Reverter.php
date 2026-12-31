<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use InvalidArgumentException;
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

/**
 * Undoes migrations that were applied to a database, the last one first, one run at a time.
 *
 * It runs what was recorded when each one was applied, so it needs no file of them. In production it erases
 * no data, unless {@see Rule::NoDrop} is off there.
 *
 * One that stopped between two steps is there as far as those that ran. In an environment for development, it
 * undoes these.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Reverter
{
    private const string NOTHING = 'nothing was undone';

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
     * @param null|Closure(int): mixed   $pause  lets some seconds pass, before it tries again what waited for a lock
     */
    public function __construct(
        private Database $database,
        private Policy $policy,
        ?Closure $say = null,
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
     * What it would undo now, in the order it would. With nothing to undo, there is none.
     *
     * Nothing runs, and nothing is written.
     *
     * @param Reach|Version $reach how far back it goes. A version is the one of the last migration that stays,
     *                             in the order they were applied in, which can be another one than that of
     *                             the versions
     *
     * @return list<PlannedReversal>
     *
     * @throws BusyException            while a run is going on
     * @throws HistoryException         when the history cannot be read, or is not of this database
     * @throws InvalidArgumentException when no migration with that version is applied
     * @throws InvalidRecordException   when what was recorded of one cannot be read
     * @throws PDOException             when the server refuses
     * @throws RefusedException         when nothing undoes one of them, it would erase data in production, or
     *                                  one stopped halfway and a person has to settle it
     */
    public function plan(Reach|Version $reach = Reach::Last): array
    {
        if ($this->lock->holder() !== null) {
            throw $this->lock->busy(self::NOTHING);
        }

        return $this->planned($reach);
    }

    /**
     * Undoes them, and gives what it undid. It stops at the first one that fails.
     *
     * @param Reach|Version              $reach as in {@see self::plan()}
     * @param null|list<PlannedReversal> $shown what that gave, where a person saw it and said yes. Then nothing
     *                                          else is undone
     *
     * @return list<PlannedReversal>
     *
     * @throws BusyException            while another run is going on
     * @throws ChangedPlanException     when that is not what it would undo any more
     * @throws FailedMigrationException when one fails. The ones that it undid before stay undone
     * @throws HistoryException         as in {@see self::plan()}
     * @throws InvalidArgumentException as there
     * @throws InvalidRecordException   as there
     * @throws PDOException             as there
     * @throws RefusedException         as there. Nothing was undone then
     */
    public function undo(Reach|Version $reach = Reach::Last, ?array $shown = null): array
    {
        $this->lock->take(self::NOTHING);

        try {
            $reversals = $this->planned($reach, $shown);

            foreach ($reversals as $reversal) {
                $flags = $reversal->attempt->isBetweenSteps() ? [Attempt::BETWEEN_STEPS] : [];
                // In the run that applied it, so that it stays in its place among the others when it fails.
                new Execution($this->database, $this->history, $this->retries, $reversal, $reversal->attempt->batch, $flags)->run($this->say);
            }

            return $reversals;
        } finally {
            $this->lock->release();
        }
    }

    /**
     * What there is to undo, when nothing stops it.
     *
     * @param null|list<PlannedReversal> $shown what a person said yes to, which was said with its warnings
     *
     * @return list<PlannedReversal>
     */
    private function planned(Reach|Version $reach, ?array $shown = null): array
    {
        $attempts = $this->history->attempts();
        $isProduction = $this->policy->isProduction($this->database->environment);
        $errors = [];

        foreach ($attempts as $attempt) {
            // What it leaves alone is for a person to settle, as in production.
            if ($attempt->isHalfway() && ($isProduction || !$attempt->isBetweenSteps())) {
                $errors[] = Status::halfway($attempt, null, $this->lock->isOff);
            }
        }

        // Which ones they are, nobody knows before that is settled.
        $chosen = $errors === [] ? self::chosen($attempts, $reach) : [];
        $files = $chosen === [] ? [] : $this->files();
        $names = $chosen === [] ? [] : TransactionlessTables::names($this->database);
        $reversals = [];

        foreach ($chosen as $attempt) {
            $reversal = $attempt->recorded->reversal();
            $isNew = $this->isNew($attempt, $files);
            $error = $this->refusal($attempt, $reversal, $isNew);

            if ($error !== null) {
                $errors[] = $error;
            } elseif ($isNew && $shown === null) {
                ($this->say)('warning: ' . Printable::name($attempt) . ' has something else in its file to undo it now, and what was recorded when it was applied is what runs. resolve takes --applied=' . Printable::id($attempt) . ", and records what the file gives.\n\n");
            }

            if ($reversal !== null) {
                $isWhole = $reversal->inTransaction && !TransactionlessTables::areIn($names, $reversal->statements());
                $reversals[] = new PlannedReversal($attempt, new Reversal($reversal->steps, $isWhole, $reversal->erases));
            }
        }

        if ($errors !== []) {
            throw new RefusedException("Nothing was undone:\n\n" . Str::join($errors, "\n\n"));
        }

        // With nothing left to undo, another run did what was asked for.
        if ($shown !== null && $reversals !== [] && self::outline($reversals) !== self::outline($shown)) {
            throw new ChangedPlanException('What would be undone is not what was shown any more, so ' . self::NOTHING . '. Another run ended meanwhile.');
        }

        return $reversals;
    }

    /**
     * The migrations to undo, the last one that was applied first.
     *
     * @param list<Attempt> $attempts the last one of each migration, in the order they were applied in. What is
     *                                there in part can be undone
     *
     * @return list<Attempt>
     */
    private static function chosen(array $attempts, Reach|Version $reach): array
    {
        $there = Arr::reverse(Arr::values(Arr::filter($attempts, static fn (Attempt $attempt): bool => $attempt->isApplied() || $attempt->isBetweenSteps())));

        if (!$reach instanceof Version) {
            $batch = Arr::firstOrNull($there)?->batch;

            return match ($reach) {
                Reach::Last => Arr::slice($there, 0, 1),
                Reach::Batch => Arr::values(Arr::filter($there, static fn (Attempt $attempt): bool => $attempt->batch === $batch)),
                Reach::All => $there,
            };
        }

        $after = [];

        foreach ($there as $attempt) {
            // With the same version in two modules, both stay.
            if ($attempt->version->value === $reach->value && $attempt->isApplied()) {
                return $after;
            }

            $after[] = $attempt;
        }

        throw new InvalidArgumentException("No migration {$reach} is applied, so nothing tells which ones ran after it. status shows the ones that are.");
    }

    /**
     * Why a migration is not undone, or null when it is.
     *
     * @param bool $isNew whether its file gives something else to undo it now
     */
    private function refusal(Attempt $attempt, ?Reversal $reversal, bool $isNew): ?string
    {
        [$name, $id] = [Printable::name($attempt), Printable::id($attempt)];
        $environment = $this->database->environment;
        $byHand = "undo it by hand, and record that with resolve --rolled-back={$id}.";

        return match (true) {
            $reversal !== null => $reversal->erases && $this->policy->isProduction($environment) && !Arr::contains($this->policy->off($environment), Rule::NoDrop)
                ? "What undoes {$name} can erase data. The policy file does not say that {$environment} is for development, so that takes Rule::NoDrop off there."
                : null,
            Arr::contains($attempt->flags, Attempt::BASELINED) => "Nothing undoes {$name}, since baseline recorded it: the database is older than it. If it has to go, {$byHand}",
            $isNew => "Nothing was recorded to undo {$name}, and its file gives that now. resolve takes --applied={$id}, and records it.",
            default => "Nothing undoes {$name}. Write a down() in its file, and record it with resolve --applied={$id}. Or {$byHand}",
        };
    }

    /**
     * Whether the file of a migration gives something to undo it now that is not what was recorded. Where it
     * gives other SQL to apply it too, that is of another change. What undoes only the steps that ran is of no
     * file.
     *
     * @param array<MigrationFile> $files by their ids
     */
    private function isNew(Attempt $attempt, array $files): bool
    {
        $file = $files[Printable::id($attempt)] ?? null;
        $isStrict = !Arr::contains($this->policy->off($this->database->environment), Rule::StrictMode);

        try {
            return $file !== null && $attempt->isApplied() && $attempt->recorded->renewed($file, $this->database->target, $isStrict, $this->policy->accepted)?->downSql !== null;
        } catch (InvalidMigrationException) {
            // It does not run, and lint says what is wrong with it.
            return false;
        }
    }

    /** @return array<MigrationFile> the ones of the project by their ids, for what they give now. Nothing here needs them */
    private function files(): array
    {
        try {
            return Arr::keyBy($this->policy->folders->migrations(), Printable::id(...));
        } catch (InvalidMigrationException) {
            return [];
        }
    }

    /**
     * What tells some reversals from others.
     *
     * @param list<PlannedReversal> $reversals
     *
     * @return list<array{int, null|string, bool}>
     */
    private static function outline(array $reversals): array
    {
        return Arr::map($reversals, static fn (PlannedReversal $planned): array => [$planned->attempt->id, $planned->attempt->recorded->downSql, $planned->reversal->inTransaction]);
    }
}
