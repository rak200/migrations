<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use PDO;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
use Rak200\Utils\Regex;

/**
 * The tables of MariaDB that have no transactions, such as those of Aria and MyISAM. What a statement
 * wrote to one stays when the statement fails, and when the transaction around it is undone.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class TransactionlessTables
{
    /** An engine that MariaDB says nothing of counts as one with none. */
    private const string TABLES = <<<'SQL'
        SELECT t.table_name AS name
        FROM information_schema.tables t
        LEFT JOIN information_schema.engines e ON e.engine = t.engine
        WHERE t.table_type IN ('BASE TABLE', 'SYSTEM VERSIONED') AND NOT (e.transactions <=> 'YES')
            AND t.table_schema NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys')
        SQL;

    /**
     * What a statement can write to a table through, with only this name in it: a view, a trigger's table,
     * or a routine. The body is null where MariaDB does not show it to the user. Of a view, it gives an
     * empty one then.
     */
    private const string WAYS = <<<'SQL'
        SELECT table_name AS name, NULLIF(view_definition, '') AS body FROM information_schema.views WHERE table_schema <> 'sys'
        UNION ALL
        SELECT event_object_table, action_statement FROM information_schema.triggers WHERE event_object_schema <> 'sys'
        UNION ALL
        SELECT routine_name, routine_definition FROM information_schema.routines WHERE routine_schema <> 'sys'
        SQL;

    /**
     * Their names, and the names of all that leads to one. There are none on PostgreSQL.
     *
     * @return list<string>
     */
    public static function names(Database $database): array
    {
        if ($database->target->engine === Engine::PostgreSQL) {
            return [];
        }

        /** @var list<array{name: string}> $tables */
        $tables = $database->run(self::TABLES)->fetchAll(PDO::FETCH_ASSOC);
        $names = Arr::map($tables, static fn (array $table): string => $table['name']);

        if ($names === []) {
            return [];
        }

        /** @var list<array{name: string, body: ?string}> $ways */
        $ways = $database->run(self::WAYS)->fetchAll(PDO::FETCH_ASSOC);

        // Again for each one found, since a trigger can call a procedure that writes to a view.
        do {
            // A body that is not shown can hold anything.
            [$found, $ways] = Arr::partition($ways, static fn (array $way): bool => $way['body'] === null || self::isIn($names, $way['body']));
            $names = [...$names, ...Arr::map(Arr::values($found), static fn (array $way): string => $way['name'])];
        } while ($found !== []);

        return $names;
    }

    /**
     * Whether one of some statements has one of the names, as a word of it. It can be the name of something
     * else, such as a column, and that does no harm.
     *
     * @param list<string>            $names
     * @param list<PreparedStatement> $statements
     */
    public static function areIn(array $names, array $statements): bool
    {
        return Iter::any($statements, static fn (PreparedStatement $statement): bool => self::isIn($names, $statement->sql));
    }

    /** @param list<string> $names */
    private static function isIn(array $names, string $sql): bool
    {
        // Some servers do not tell `Logs` from `logs`.
        return Iter::any($names, static fn (string $name): bool => Regex::matches('~(?<!\w)' . Regex::quote($name, '~') . '(?!\w)~i', $sql));
    }
}
