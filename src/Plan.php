<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\UnsupportedTargetException;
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
     * @throws UnsupportedTargetException when the server is older than migrations run on
     * @throws InvalidMigrationException  when a step of one of them cannot be rendered, or drops, renames
     *                                    or truncates
     */
    public function __construct(
        /** The server the plan is for. */
        public Target $target,
        MigrationFile ...$files
    ) {
        $oldest = $target->engine->oldest();

        if (!$target->dialect->versionAtLeast($oldest)) {
            throw new UnsupportedTargetException(
                "Migrations run on {$target->engine->name} from {$oldest}, and this server is {$target->dialect->version}."
            );
        }

        $this->migrations = Arr::map(Arr::values($files), static function (MigrationFile $file) use ($target): PlannedMigration {
            $migration = new PlannedMigration($file, $target);
            DropGuard::check($migration, $target->engine);

            return $migration;
        });
    }
}
