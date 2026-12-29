<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use PDO;
use PDOException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;

/**
 * The table of the {@see History}: where it is, how it is made, and whether this release reads it.
 *
 * The comment of the table says what it is and which format it has, so one question answers both.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class HistoryTable
{
    private const string COMMENT = 'rak200/migrations, format ';

    /** The format of the table. A release that changes it has to go on reading this one. */
    private const int FORMAT = 1;

    /** MariaDB's number for the error of a table that is not there, or whose database is not. */
    private const int NO_SUCH_TABLE = 1146;

    /** Where MariaDB says which tables there are. A view and a sequence are there too. */
    private const string MARIADB_TABLES = "information_schema.tables WHERE table_type IN ('BASE TABLE', 'SYSTEM VERSIONED')";

    /**
     * The same on PostgreSQL. The tables of an extension, such as PostGIS, come with it, and say nothing
     * of the application.
     */
    private const string POSTGRESQL_TABLES = "pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'p', 'f') AND n.nspname <> 'information_schema' AND n.nspname NOT LIKE 'pg\\_%' AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')";

    /**
     * With its engine stated, since a table with no transactions would keep the row of a migration that was
     * undone. The collation tells `Blog` from `blog`, as the folders of the modules do.
     */
    private const string MARIADB = <<<'SQL'
        CREATE TABLE %1$s (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            module VARCHAR(255),
            version VARCHAR(255) NOT NULL,
            name VARCHAR(255) NOT NULL,
            direction VARCHAR(255) NOT NULL,
            state VARCHAR(255) NOT NULL,
            batch INT NOT NULL,
            checksum VARCHAR(255) NOT NULL,
            file_checksum VARCHAR(255) NOT NULL,
            dialect VARCHAR(255) NOT NULL,
            dialect_version VARCHAR(255) NOT NULL,
            `sql` LONGTEXT NOT NULL,
            down_sql LONGTEXT,
            touched LONGTEXT,
            runner_version VARCHAR(255),
            sql_builder_version VARCHAR(255),
            statements_total INT NOT NULL,
            statements_done INT NOT NULL,
            error_code VARCHAR(255),
            started_at DATETIME(6) NOT NULL,
            finished_at DATETIME(6),
            duration_ms BIGINT,
            db_user VARCHAR(512) NOT NULL,
            os_user VARCHAR(255),
            host VARCHAR(255),
            code_version VARCHAR(255),
            flags LONGTEXT NOT NULL
        ) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin COMMENT = '%2$s'
        SQL;

    /**
     * One statement, so all of it or nothing. It looks for the schema first, since `IF NOT EXISTS` asks for
     * the right to create one even where it is there.
     */
    private const string POSTGRESQL = <<<'SQL'
        DO $$ BEGIN
            IF NOT EXISTS (SELECT 1 FROM pg_namespace WHERE nspname = '%3$s') THEN
                CREATE SCHEMA "%3$s";
            END IF;

            CREATE TABLE %1$s (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                module TEXT,
                version TEXT NOT NULL,
                name TEXT NOT NULL,
                direction TEXT NOT NULL,
                state TEXT NOT NULL,
                batch INTEGER NOT NULL,
                checksum TEXT NOT NULL,
                file_checksum TEXT NOT NULL,
                dialect TEXT NOT NULL,
                dialect_version TEXT NOT NULL,
                sql TEXT NOT NULL,
                down_sql TEXT,
                touched TEXT,
                runner_version TEXT,
                sql_builder_version TEXT,
                statements_total INTEGER NOT NULL,
                statements_done INTEGER NOT NULL,
                error_code TEXT,
                started_at TIMESTAMP(6) NOT NULL,
                finished_at TIMESTAMP(6),
                duration_ms BIGINT,
                db_user TEXT NOT NULL,
                os_user TEXT,
                host TEXT,
                code_version TEXT,
                flags TEXT NOT NULL
            );

            COMMENT ON TABLE %1$s IS '%2$s';
        END $$
        SQL;

    /** Its whole name, quoted, for SQL. */
    public string $name;

    /** The schema it is in, or the database on MariaDB. */
    private string $schema;

    private string $table;

    /**
     * It asks the server nothing yet.
     *
     * @param null|array{string, string} $place the schema and the name of another one than the policy says
     */
    public function __construct(
        private Database $database,
        private Policy $policy,
        ?array $place = null
    ) {
        [$this->schema, $this->table] = $place ?? match ($database->target->engine) {
            Engine::MariaDB => [self::application($database) . ($policy->historyOwnDatabase ? '_migrations' : ''), "{$policy->history}_history"],
            Engine::PostgreSQL => [$policy->history, 'history'],
        };

        $quote = $database->target->dialect->quoteSingleIdentifier(...);
        $this->name = "{$quote($this->schema)}.{$quote($this->table)}";
    }

    /**
     * Whether it is there. It is not until a command writes in it.
     *
     * @throws HistoryException when a newer release made it, or it is a table of something else
     * @throws PDOException     when the server refuses, such as to a user with no right to it
     */
    public function exists(): bool
    {
        $comment = $this->database->run(match ($this->database->target->engine) {
            Engine::MariaDB => 'SELECT table_comment FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
            Engine::PostgreSQL => "SELECT COALESCE(obj_description(c.oid, 'pg_class'), '') FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?",
        }, $this->schema, $this->table)->fetchColumn();

        if ($comment === false) {
            $this->refuseHidden();

            return false;
        }

        if ($comment !== self::COMMENT . self::FORMAT) {
            throw new HistoryException(
                Str::startsWith((string) $comment, self::COMMENT)
                    ? "A newer release of rak200/migrations made the history {$this->name}, and this one does not read it. Update it in this project."
                    : "The table {$this->name} is there, and is not a history of rak200/migrations. history(), in the policy, takes another name for it."
            );
        }

        return true;
    }

    /**
     * Makes it, unless it is there. On MariaDB, that commits a transaction that is open.
     *
     * @throws HistoryException when a newer release made it, it is a table of something else, or the server
     *                          refuses to make it, such as for a user who cannot make tables
     */
    public function create(): void
    {
        if ($this->exists()) {
            return;
        }

        try {
            if ($this->database->target->engine === Engine::MariaDB && $this->policy->historyOwnDatabase) {
                $this->database->run("CREATE DATABASE IF NOT EXISTS {$this->database->target->dialect->quoteSingleIdentifier($this->schema)} CHARACTER SET utf8mb4");
            }

            $this->database->run(Str::format(match ($this->database->target->engine) {
                Engine::MariaDB => self::MARIADB,
                Engine::PostgreSQL => self::POSTGRESQL,
            }, $this->name, self::COMMENT . self::FORMAT, $this->schema));
        } catch (PDOException $error) {
            throw new HistoryException("The history {$this->name} cannot be made, and without it nothing runs. The server says: " . Printable::text($error->getMessage()), previous: $error);
        }
    }

    /** Whether the application has no table, so that nothing is left of what the history says. */
    public function isAlone(): bool
    {
        $dialect = $this->database->target->dialect;

        $others = match (true) {
            !$dialect instanceof MariaDbDialect => self::POSTGRESQL_TABLES . ' AND NOT (n.nspname = ? AND c.relname = ?)',
            // The tables of the application can all be in other databases, and its own have none.
            $dialect->schemas === SchemaNames::Database => self::MARIADB_TABLES . " AND NOT (table_schema = ? AND table_name = ?) AND table_schema NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys')",
            default => self::MARIADB_TABLES . " AND NOT (table_schema = ? AND table_name = ?) AND table_schema = {$dialect->quoteValue(self::application($this->database))}",
        };

        return !$this->database->run("SELECT EXISTS (SELECT 1 FROM {$others})", $this->schema, $this->table)->fetchColumn();
    }

    /**
     * Whether the database has tables that no history tells of, which can be older than the migrations. With
     * the history of another project there, they can be of that one, and nothing says which are not.
     *
     * This one tells of nothing either: who asks has read that it is not there, or has no row, as in a dump of
     * the schema alone.
     */
    public function hasOlderTables(): bool
    {
        $ours = self::COMMENT . '%';
        $application = self::application($this->database);

        return (bool) $this->database->run(...match ($this->database->target->engine) {
            // Of this database alone, even where a schema is one: the others can be of other applications.
            Engine::MariaDB => [
                'SELECT EXISTS (SELECT 1 FROM ' . self::MARIADB_TABLES . ' AND table_schema = ? AND NOT (table_schema = ? AND table_name = ?)) AND NOT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema IN (?, ?) AND table_comment LIKE ? AND NOT (table_schema = ? AND table_name = ?))',
                $application,
                $this->schema,
                $this->table,
                $application,
                "{$application}_migrations",
                $ours,
                $this->schema,
                $this->table,
            ],
            Engine::PostgreSQL => [
                'SELECT EXISTS (SELECT 1 FROM ' . self::POSTGRESQL_TABLES . " AND NOT (n.nspname = ? AND c.relname = ?)) AND NOT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind = 'r' AND obj_description(c.oid, 'pg_class') LIKE ? AND NOT (n.nspname = ? AND c.relname = ?))",
                $this->schema,
                $this->table,
                $ours,
                $this->schema,
                $this->table,
            ],
        })->fetchColumn();
    }

    /**
     * Whether there are tables where a new one would go: in this database on MariaDB, and in the first
     * schema of the search path on PostgreSQL. A history does not count.
     */
    public function hasTables(): bool
    {
        return (bool) $this->database->run(match ($this->database->target->engine) {
            Engine::MariaDB => 'SELECT EXISTS (SELECT 1 FROM ' . self::MARIADB_TABLES . ' AND table_schema = DATABASE() AND table_comment NOT LIKE ?)',
            Engine::PostgreSQL => 'SELECT EXISTS (SELECT 1 FROM ' . self::POSTGRESQL_TABLES . " AND n.nspname = current_schema() AND COALESCE(obj_description(c.oid, 'pg_class'), '') NOT LIKE ?)",
        }, self::COMMENT . '%')->fetchColumn();
    }

    /**
     * The other histories of the same database that this release and this user can read: those of other
     * projects, and the one of this project, where its policy gave the history another place.
     *
     * @return list<self>
     */
    public function others(): array
    {
        $application = self::application($this->database);

        /** @var list<array{place: string, name: string}> $tables */
        $tables = $this->database->run(...match ($this->database->target->engine) {
            // It lists no table that the user has no right to.
            Engine::MariaDB => [
                'SELECT table_schema AS place, table_name AS name FROM information_schema.tables WHERE table_comment = ? AND NOT (table_schema = ? AND table_name = ?) AND table_schema IN (?, ?)',
                self::COMMENT . self::FORMAT,
                $this->schema,
                $this->table,
                $application,
                "{$application}_migrations",
            ],
            Engine::PostgreSQL => [
                "SELECT n.nspname AS place, c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE obj_description(c.oid, 'pg_class') = ? AND NOT (n.nspname = ? AND c.relname = ?) AND c.relkind = 'r' AND has_schema_privilege(n.oid, 'USAGE') AND has_table_privilege(c.oid, 'SELECT')",
                self::COMMENT . self::FORMAT,
                $this->schema,
                $this->table,
            ],
        })->fetchAll(PDO::FETCH_ASSOC);

        return Arr::map($tables, fn (array $table): self => new self($this->database, $this->policy, [$table['place'], $table['name']]));
    }

    /**
     * Fails for a table that the user has no right to. MariaDB hides such a table where it lists them, and
     * the history would read as one where nothing was applied. It says so only when the table is read.
     */
    private function refuseHidden(): void
    {
        if ($this->database->target->engine !== Engine::MariaDB) {
            return;
        }

        try {
            $this->database->run("SELECT 1 FROM {$this->name} LIMIT 0");
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) !== self::NO_SUCH_TABLE) {
                throw $error;
            }
        }
    }

    /** The database of the application, whose name follows the one of its server, which has no slash. */
    private static function application(Database $database): string
    {
        return Str::after($database->name, '/');
    }
}
