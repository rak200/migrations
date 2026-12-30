<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
use Throwable;

/**
 * A migration with its steps rendered for a target.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class PlannedMigration
{
    /**
     * The steps, in the order they run.
     *
     * @var list<PlannedStep>
     */
    public readonly array $steps;

    /**
     * Whether it runs in a transaction, so that a failure undoes all of it. A
     * {@see NonTransactionalMigration} does not.
     *
     * On MariaDB, only when every step is a builder that reads or writes rows, in tables that have
     * transactions. A change to a table commits by itself there, and raw SQL can be one.
     */
    public readonly bool $inTransaction;

    /** The checksum of the file the steps came from. The file can change before they run. */
    public readonly string $fileChecksum;

    private readonly Migration $migration;

    private ?Reversal $reversal = null;

    /**
     * Loads the migration and renders each of its steps. Nothing runs.
     *
     * @param list<string> $transactionless the names of the tables of the server that have no transactions,
     *                                      and of all that leads to one, such as a view
     * @param bool         $isStrict        whether the server refuses a value that does not fit, as it does
     *                                      unless {@see Rule::StrictMode} is off
     *
     * @throws InvalidMigrationException when one cannot be rendered. The message names the file and
     *                                   the step, counted from 1.
     */
    public function __construct(
        /** The migration's file. */
        public readonly MigrationFile $file,
        /** The server it is rendered for. */
        public readonly Target $target,
        array $transactionless = [],
        private readonly bool $isStrict = true
    ) {
        $this->fileChecksum = $file->checksum();
        $this->migration = $file->load();
        $this->steps = $this->rendered($this->migration->up(...));
        // PostgreSQL has none of those tables.
        $this->inTransaction = $this->isTransactional($this->steps) && ($target->engine === Engine::PostgreSQL || !TransactionlessTables::areIn($transactionless, $this->statements()));
    }

    /**
     * What undoes it: the steps of its `down()`, when it is a {@see ReversibleMigration}. When it is not, what
     * the builder of each of its steps gives, the last step first.
     *
     * @throws InvalidMigrationException when a step of its `down()` cannot be rendered. The message names the
     *                                   file and the step, counted from 1.
     */
    public function reversal(): Reversal
    {
        return $this->reversal ??= $this->migration instanceof ReversibleMigration
            ? $this->undoneBy($this->rendered($this->migration->down(...), ' of down()'))
            : $this->derived($this->steps);
    }

    /**
     * What undoes only its first steps, where it stopped after them: what the builder of each gives, the last
     * one first. With a `down()` of its own there is nothing, since that is for all of the migration.
     *
     * @internal
     *
     * @param int $steps how many of them
     */
    public function reversalOf(int $steps): Reversal
    {
        return $this->migration instanceof ReversibleMigration
            ? new Reversal(reason: 'Its down() is for all of it.')
            : $this->derived(Arr::slice($this->steps, 0, $steps));
    }

    /**
     * Every statement, in the order they run.
     *
     * @return list<PreparedStatement>
     */
    public function statements(): array
    {
        return Arr::flatMap($this->steps, static fn (PlannedStep $step): array => $step->statements);
    }

    /**
     * Renders the steps that a method of the migration gives.
     *
     * @param Closure(Dialect): iterable<RawSql|Statement> $give
     * @param string                                       $of   what to say of the method, after the number of a step
     *
     * @return list<PlannedStep>
     *
     * @throws InvalidMigrationException when one cannot be rendered
     */
    private function rendered(Closure $give, string $of = ''): array
    {
        $steps = [];

        try {
            // By hand, as the keys of a `yield from` repeat and iterator_to_array() would lose steps.
            foreach ($give($this->target->dialect) as $step) {
                $steps[] = new PlannedStep($step, $this->target);
            }
        } catch (Throwable $error) {
            $number = Arr::count($steps) + 1;

            throw new InvalidMigrationException("{$this->file->path}, step {$number}{$of}: {$error->getMessage()}", previous: $error);
        }

        return $steps;
    }

    /**
     * Whether some steps of the migration run in a transaction, as far as they say themselves.
     *
     * @param list<PlannedStep> $steps
     */
    private function isTransactional(array $steps): bool
    {
        return match (true) {
            $this->migration instanceof NonTransactionalMigration => false,
            $this->target->engine === Engine::PostgreSQL => true,
            default => Iter::every($steps, static fn (PlannedStep $step): bool => $step->source instanceof PreparableStatement || $step->statements === []),
        };
    }

    /**
     * What the builders of some steps give to undo them, or why one gives nothing.
     *
     * @param list<PlannedStep> $ran from the first one of the migration on
     */
    private function derived(array $ran): Reversal
    {
        $steps = [];

        foreach ($ran as $index => $step) {
            try {
                $steps[] = $step->reverse($this->target);
            } catch (Throwable $error) {
                $number = $index + 1;

                return new Reversal(reason: "It has no down(), and step {$number} gives none: {$error->getMessage()}");
            }
        }

        return $this->undoneBy(Arr::reverse($steps));
    }

    /** @param list<PlannedStep> $steps */
    private function undoneBy(array $steps): Reversal
    {
        return new Reversal(
            Arr::map($steps, static fn (PlannedStep $step): array => $step->statements),
            $this->isTransactional($steps),
            Iter::any($steps, fn (PlannedStep $step): bool => DataLoss::isPossible($step, $this->target, $this->isStrict))
        );
    }
}
