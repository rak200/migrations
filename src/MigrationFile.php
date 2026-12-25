<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use InvalidArgumentException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Utils\Path;
use Rak200\Utils\Regex;

use function get_debug_type;

/**
 * A migration's file: who it is, read from its name, and the migration it returns.
 *
 * Its module and its version identify it. Its name is only for people.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class MigrationFile
{
    /** The time the migration was created, from the start of the file's name. */
    public Version $version;

    /** What the file's name says after the version, such as `add_plan_to_users`. */
    public string $name;

    /**
     * Reads the file's name, and not yet the file.
     *
     * @throws InvalidMigrationException when the name is not `<version>_<name>.php`
     */
    public function __construct(
        /** The file, as an absolute path or one from the current folder. */
        public string $path,
        /** The module the migration belongs to, or null in a project with one folder. */
        public ?string $module = null
    ) {
        $match = Regex::matchOrNull('/^([0-9]+)_([a-z0-9_]+)\.php$/D', Path::basename($path));

        if ($match === null) {
            throw new InvalidMigrationException(
                "The name of a migration is <version>_<name>.php, such as 20261216143000_add_plan_to_users.php, with the name in lower case; '{$path}' is not."
            );
        }

        try {
            $this->version = new Version($match[1]);
        } catch (InvalidArgumentException $error) {
            throw new InvalidMigrationException("{$path}: {$error->getMessage()}", previous: $error);
        }

        $this->name = $match[2];
    }

    /**
     * The migration the file returns. The file is included again on each call.
     *
     * @throws InvalidMigrationException when it returns anything else
     */
    public function load(): Migration
    {
        // In a function of its own, so that the file sees no variable of this one, nor $this.
        $migration = (static fn (string $path): mixed => require $path)($this->path);

        if (!$migration instanceof Migration) {
            throw new InvalidMigrationException(
                "{$this->path} has to return a " . Migration::class . ', and returned ' . get_debug_type($migration) . '.'
            );
        }

        return $migration;
    }
}
