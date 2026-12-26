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
     * @param list<MigrationFile> $files the migrations, in the order they run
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
        public array $off = []
    ) {
        $this->migrations = Arr::map($files, static function (MigrationFile $file) use ($target, $off): PlannedMigration {
            $migration = new PlannedMigration($file, $target);

            if (!Arr::contains($off, Rule::NoDrop)) {
                DropGuard::check($migration, $target->engine);
            }

            return $migration;
        });
    }
}
