<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use PDO;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;

use function is_array;
use function is_string;

/**
 * A connection to a database, with what the project knows of it.
 *
 * The environment and the names can come as `getenv()` gives them: false, or an empty string, is the
 * same as nothing.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Connection
{
    /** The environment the database belongs to, such as `production` or `ci`. */
    public string $environment;

    /**
     * The names its database can have, as {@see Database} reads them. None when the project gave none.
     *
     * @var list<string>
     */
    public array $databases;

    /**
     * Takes a connection that is open.
     *
     * @param null|false|list<null|false|string>|string $database the name of the database, or each one it can have
     *
     * @throws InvalidPolicyException with no environment, since the rules that are on depend on it
     */
    public function __construct(
        /** The connection, of a user who can change tables. */
        public PDO $pdo,
        false|string|null $environment,
        array|false|string|null $database = null
    ) {
        if (!is_string($environment) || Str::isBlank($environment)) {
            throw new InvalidPolicyException('A connection has to say its environment, such as production or ci, and this one does not.');
        }

        $this->environment = $environment;
        $names = Arr::map(is_array($database) ? $database : [$database], static fn (false|string|null $name): string => Str::trim((string) $name));
        $this->databases = Arr::values(Arr::filter($names, static fn (string $name): bool => $name !== ''));
    }
}
