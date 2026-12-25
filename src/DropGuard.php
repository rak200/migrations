<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Utils\Regex;

/**
 * The rule that a migration drops, renames and truncates nothing.
 *
 * It reads the text of each statement, a builder's too, as the server does. It guards against a
 * mistake, and is no barrier: it does not see a `DELETE`, nor SQL that `EXECUTE` builds.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class DropGuard
{
    /** Comments on MariaDB, and what is quoted. Of one that starts with `/*!`, only the marks: the server runs the rest. */
    private const string MARIADB = <<<'REGEX'
        ~
            /\*M?!\d*+ | \*/(?!\*)
            | /\*[^*]*+(?:\*(?!/)[^*]*+)*+\*/
            | (?:--(?=\s)|\#)[^\n]*+
            | (?<quoted>
                "[^"\\]*+(?:\\.[^"\\]*+)*+"
                | '[^'\\]*+(?:\\.[^'\\]*+)*+'
                | `[^`]*+(?:``[^`]*+)*+`
            )
        ~sx
        REGEX;

    /** The same on PostgreSQL, where a comment can hold another, and dollars quote too. */
    private const string POSTGRESQL = <<<'REGEX'
        ~
            (/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?1))*+\*/)
            | --[^\n]*+
            | (?<quoted>
                "[^"]*+(?:""[^"]*+)*+"
                | \b[eE]'[^'\\]*+(?:(?:\\.|'')[^'\\]*+)*+'
                | '[^']*+'
                | \$([\w\x80-\xFF]*+)\$[^$]*+(?:\$(?!\g{3}\$)[^$]*+)*+\$\g{3}\$
            )
        ~sx
        REGEX;

    /** PostgreSQL's `DO`, and the code it runs, which is quoted. */
    private const string DO = <<<'REGEX'
        ~^((?:\s|--[^\n]*+|/\*.*?\*/)*+DO\b[^$']*+)(\$[^$]*+\$|')(.*)\2~is
        REGEX;

    /** Where a statement starts: at the beginning, in a block, and after MariaDB's `SET STATEMENT … FOR`. */
    private const string START = '(?:^ ?|; ?|\b(?:BEGIN|ATOMIC|THEN|ELSE|LOOP|REPEAT|DO|FOR) )';

    /** An `ALTER TABLE`, up to the start of one of its changes. */
    private const string ALTER = 'ALTER (?:(?:ONLINE|IGNORE) )*+TABLE (?:IF EXISTS )?+(?:ONLY )?+\S+ (?:\* )?+(?:NOWAIT |WAIT \d+ )?+(?:[^;]*?, ?)?';

    /**
     * Refuses a migration with a step that drops, renames or truncates.
     *
     * @throws InvalidMigrationException with the file, the step, and what to write instead
     */
    public static function check(PlannedMigration $migration, Engine $engine): void
    {
        foreach ($migration->steps as $index => $step) {
            foreach ($step->statements as $statement) {
                $refusal = self::refusal($statement->sql, $engine);

                if ($refusal !== null) {
                    $number = $index + 1;

                    throw new InvalidMigrationException("{$migration->file->path}, step {$number}: {$refusal}");
                }
            }
        }
    }

    /** Why a statement is refused, and what to write instead, or null when it is not. */
    public static function refusal(string $sql, Engine $engine): ?string
    {
        $text = self::outline($sql, $engine);
        $starts = static fn (string $pattern): bool => Regex::matches('~' . self::START . $pattern . '~i', $text);
        $changes = static fn (string $pattern): bool => $starts(self::ALTER . $pattern);

        // What an ALTER TABLE drops or renames that is neither the table nor a column of it.
        $other = match ($engine) {
            Engine::MariaDB => '(?!(?:INDEX|KEY|PRIMARY|FOREIGN|CONSTRAINT|PERIOD(?: IF EXISTS)? FOR)\b)',
            Engine::PostgreSQL => '(?!CONSTRAINT\b)',
        };

        return match (true) {
            $starts('DROP TABLES? ') => 'It drops a table, and its rows do not come back. Keep the table, and drop only its foreign keys.',
            $starts('DROP (?:SCHEMA|DATABASE) ') => 'It drops a whole schema or database, and the rows of its tables do not come back. Keep the schema, with its tables.',
            $starts('CREATE OR REPLACE (?:TABLE|SCHEMA|DATABASE) ') => 'CREATE OR REPLACE drops what is already there, and its rows do not come back. Write CREATE.',
            $starts('DROP (?:TYPE|DOMAIN|COLLATION|EXTENSION) [^;]*\bCASCADE\b') => 'CASCADE also drops the columns that use it. Without CASCADE, the server refuses, and says which they are.',
            $starts('TRUNCATE (?!\()'), $changes('TRUNCATE PARTITION ') => 'It truncates a table, and its rows do not come back. If they have to go, write a DELETE.',
            $engine === Engine::MariaDB && $changes('DROP PARTITION ') => 'It drops a partition, and its rows do not come back. CONVERT PARTITION … TO TABLE … keeps them in a table of their own.',
            $changes('DROP SYSTEM VERSIONING') => 'It drops the history of a table, and those rows do not come back. Leave it versioned.',
            $changes("DROP {$other}") => 'It drops a column, and its values do not come back. Keep the column, let it take NULL, and drop only the keys, indexes and constraints on it.',
            $changes('CHANGE ') => 'CHANGE can rename a column, and the code still running looks for the old name. Write MODIFY to change its type, or add a new column and copy the values to it.',
            $starts('RENAME TABLES? '), $starts('ALTER SCHEMA \S+ RENAME '), $changes('SET SCHEMA '), $changes("RENAME {$other}") => 'It renames a table or a column, and the code still running looks for the old name. Create the new one, copy the data to it, and keep the old one.',
            default => null,
        };
    }

    /** The words of a statement, one space apart, with `"` for each thing quoted, and no comments. */
    private static function outline(string $sql, Engine $engine): string
    {
        [$pattern, $sql] = match ($engine) {
            Engine::MariaDB => [self::MARIADB, $sql],
            Engine::PostgreSQL => [self::POSTGRESQL, Regex::replace(self::DO, '$1 $3 ', $sql)],
        };

        $text = Regex::replaceCallback($pattern, static fn (array $match): string => isset($match['quoted']) ? ' " ' : ' ', $sql);

        return Regex::replace('~\s++~', ' ', Regex::replace('~\s*+\.\s*+~', '.', $text));
    }
}
