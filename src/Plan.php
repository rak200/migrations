<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Utils\Arr;

/**
 * What a run is going to do: every statement of its migrations, for a target.
 *
 * A plan that exists is whole. MariaDB cannot undo a change to a table, so what the target would
 * refuse has to be known before the first statement runs.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Plan
{
    /**
     * The migrations, in the order given.
     *
     * @var list<PlannedMigration>
     */
    public array $migrations;

    /**
     * Renders every migration, and runs nothing.
     *
     * @param list<MigrationFile> $files           the migrations, in the order they run
     * @param list<string>        $transactionless the names of the tables of the server that have no
     *                                             transactions, and of all that leads to one, such as a view
     *
     * @throws InvalidMigrationException when a step of one of them cannot be rendered, or breaks a rule
     *                                   that is on
     */
    public function __construct(
        /** The server the plan is for. */
        public Target $target,
        array $files,
        /**
         * The rules of policy that are off, as {@see Policy::off()} gives them.
         *
         * @var list<Rule>
         */
        public array $off = [],
        array $transactionless = []
    ) {
        $this->migrations = Arr::map($files, static function (MigrationFile $file) use ($target, $off, $transactionless): PlannedMigration {
            $migration = new PlannedMigration($file, $target, $transactionless, !Arr::contains($off, Rule::StrictMode));

            if (!Arr::contains($off, Rule::NoDrop)) {
                DropGuard::check($migration, $target->engine);
            }

            // It is recorded with the migration, so what is wrong in a down() has to be known now too.
            $migration->reversal();

            return $migration;
        });
    }
}
