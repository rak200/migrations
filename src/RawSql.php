<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;

/**
 * A step written in SQL, for what the builders cannot say, such as a trigger. Each engine has its own.
 *
 * It is one statement or a list of them, since the same change can take one statement on an engine
 * and two on the other. An empty list says that an engine has nothing to run, and an engine left out
 * is refused.
 *
 * The SQL is what `PDO::prepare()` takes, and it binds no value. So PostgreSQL's `?` operator is
 * written `??`, but for inside quotes and `$$ … $$`, where it is text.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class RawSql
{
    /**
     * Takes the SQL of each engine, best given by name.
     *
     * @param null|list<string>|string $mariadb the statements for MariaDB
     * @param null|list<string>|string $pgsql   the statements for PostgreSQL
     */
    public function __construct(private array|string|null $mariadb = null, private array|string|null $pgsql = null) {}

    /**
     * The statements for an engine, in order.
     *
     * @return list<string>
     *
     * @throws InvalidMigrationException when the engine was left out, or a statement is blank
     */
    public function statements(Engine $engine): array
    {
        $sql = match ($engine) {
            Engine::MariaDB => $this->mariadb,
            Engine::PostgreSQL => $this->pgsql,
        };

        if ($sql === null) {
            throw new InvalidMigrationException(
                "The raw SQL has nothing for {$engine->name}. Give it as {$engine->value}:, or an empty list when there is nothing to run there."
            );
        }

        $statements = Arr::is($sql) ? Arr::values($sql) : [$sql];

        if (Arr::findOrNull($statements, Str::isBlank(...)) !== null) {
            throw new InvalidMigrationException(
                "A statement of the raw SQL for {$engine->name} is blank. An empty list says that there is nothing to run."
            );
        }

        return $statements;
    }
}
