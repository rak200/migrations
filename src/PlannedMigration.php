<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
use Rak200\Utils\Str;
use Throwable;

/**
 * A migration with its steps rendered for a target.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class PlannedMigration
{
    /**
     * The steps, in the order they run.
     *
     * @var list<PlannedStep>
     */
    public array $steps;

    /**
     * Whether it runs in a transaction, so that a failure undoes all of it. A
     * {@see NonTransactionalMigration} does not.
     *
     * On MariaDB, only when every step is a builder that reads or writes rows, in tables that have
     * transactions. A change to a table commits by itself there, and raw SQL can be one.
     */
    public bool $inTransaction;

    /** The checksum of the file the steps came from. The file can change before they run. */
    public string $fileChecksum;

    /**
     * Loads the migration and renders each of its steps. Nothing runs.
     *
     * @param list<string> $transactionless the names of the tables of the server that have no transactions,
     *                                      and of all that leads to one, such as a view
     *
     * @throws InvalidMigrationException when one cannot be rendered. The message names the file and
     *                                   the step, counted from 1.
     */
    public function __construct(
        /** The migration's file. */
        public MigrationFile $file,
        /** The server it is rendered for. */
        public Target $target,
        array $transactionless = []
    ) {
        $this->fileChecksum = $file->checksum();
        $migration = $file->load();
        $steps = [];

        try {
            // By hand, as the keys of a `yield from` repeat and iterator_to_array() would lose steps.
            foreach ($migration->up($target->dialect) as $step) {
                $steps[] = new PlannedStep($step, $target);
            }
        } catch (Throwable $error) {
            $number = Arr::count($steps) + 1;

            throw new InvalidMigrationException("{$file->path}, step {$number}: {$error->getMessage()}", previous: $error);
        }

        $this->steps = $steps;
        $this->inTransaction = match (true) {
            $migration instanceof NonTransactionalMigration => false,
            $target->engine === Engine::PostgreSQL => true,
            default => !$this->mentions($transactionless)
                && Iter::every($steps, static fn (PlannedStep $step): bool => $step->source instanceof PreparableStatement || $step->statements === []),
        };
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
     * Whether its SQL has one of some names, such as those that {@see TransactionlessTables} gives.
     *
     * @internal
     *
     * @param list<string> $names
     */
    public function mentions(array $names): bool
    {
        return TransactionlessTables::areIn($names, Str::join(Arr::map($this->statements(), static fn (PreparedStatement $statement): string => $statement->sql), "\n"));
    }
}
