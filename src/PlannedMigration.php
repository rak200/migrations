<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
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
     * Whether it runs in a transaction, so that a failure undoes all of it.
     *
     * On MariaDB, only when every step is a builder that reads or writes rows. A change to a table
     * commits by itself there, and raw SQL can be one.
     */
    public bool $inTransaction;

    /** The checksum of the file the steps came from. The file can change before they run. */
    public string $fileChecksum;

    /**
     * Loads the migration and renders each of its steps. Nothing runs.
     *
     * @throws InvalidMigrationException when one cannot be rendered. The message names the file and
     *                                   the step, counted from 1.
     */
    public function __construct(
        /** The migration's file. */
        public MigrationFile $file,
        /** The server it is rendered for. */
        public Target $target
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
        $this->inTransaction = $target->engine === Engine::PostgreSQL || Iter::every(
            $steps,
            static fn (PlannedStep $step): bool => $step->source instanceof PreparableStatement || $step->statements === []
        );
    }
}
