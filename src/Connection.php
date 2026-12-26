<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use PDO;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Utils\Str;

use function is_string;

/**
 * A connection to a database, with what the project knows of it.
 *
 * The environment and the name can come as `getenv()` gives them: false, or an empty string, is the
 * same as nothing.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Connection
{
    /** The environment the database belongs to, such as `production` or `ci`. */
    public string $environment;

    /** The name of the database, or null when the project gave none. */
    public ?string $database;

    /**
     * Takes a connection that is open.
     *
     * @throws InvalidPolicyException with no environment, since the rules that are on depend on it
     */
    public function __construct(
        /** The connection, of a user who can change tables. */
        public PDO $pdo,
        false|string|null $environment,
        false|string|null $database = null
    ) {
        if (!is_string($environment) || Str::isBlank($environment)) {
            throw new InvalidPolicyException('A connection has to say its environment, such as production or ci, and this one does not.');
        }

        $this->environment = $environment;
        $this->database = is_string($database) && !Str::isBlank($database) ? $database : null;
    }
}
