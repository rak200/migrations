<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;

use function var_export;

/**
 * The database that migrations run on: the one the project named, on a connection with what their
 * statements take for granted.
 *
 * A statement runs through `prepare()`, which refuses two at once. `exec()` would run them both.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Database
{
    /** How long, in seconds, a transaction can do nothing before the server ends it, with its locks. */
    private const int IDLE_TRANSACTION = 30;

    /** The same for a session with no transaction, which can have the {@see RunLock}. */
    private const int IDLE_SESSION = 600;

    /** The connection, with its settings made. */
    public PDO $pdo;

    /** The server, for the {@see Plan} of a run. */
    public Target $target;

    /** What the server calls the database, such as `db-1/app`. */
    public string $name;

    /** The environment it belongs to, as the {@see Connection} says. */
    public string $environment;

    /** How long a statement waits for a lock on this connection. */
    public LockTimeout $lockTimeout;

    /**
     * Asks the server which database it is, and only then sets the connection. It writes nothing.
     *
     * @param null|LockTimeout $lockTimeout how long a statement waits for a lock, in the place of what
     *                                      the policy says for the environment
     *
     * @throws ConnectionException        for another database than the project named, or none named,
     *                                    unless {@see Rule::RightDatabase} is off, for a connection
     *                                    that chose no database, and for a transaction that is open
     * @throws UnsupportedTargetException for a server that migrations do not run on, or that the
     *                                    policy does not have
     */
    public function __construct(Connection $connection, Policy $policy, ?LockTimeout $lockTimeout = null)
    {
        $this->pdo = $connection->pdo;
        $this->environment = $connection->environment;
        $this->lockTimeout = $lockTimeout ?? $policy->lockTimeoutFor($connection->environment);
        $this->target = self::target($this->pdo, $policy);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        // A row then arrives as the server gives it, with NULL and numbers in it, whatever the project prefers.
        $this->pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_NATURAL);
        $this->pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_NATURAL);
        $this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);

        // The first change to a table would commit it on MariaDB, and nothing would on PostgreSQL.
        if ($this->pdo->inTransaction()) {
            throw new ConnectionException('The connection has a transaction open, and a migration opens and commits its own.');
        }

        $off = $policy->off($this->environment);
        $this->name = $this->ask(match ($this->target->engine) {
            Engine::MariaDB => "SELECT CONCAT(@@hostname, '/', DATABASE())",
            Engine::PostgreSQL => "SELECT CONCAT(system_identifier, '/', current_database()) FROM pg_control_system()",
        });

        // MariaDB takes a connection to no database, and there the history would have no place.
        if ($this->name === '') {
            throw new ConnectionException('The connection chose no database. Its DSN takes one, as in dbname=app.');
        }

        if (!Arr::contains($off, Rule::RightDatabase) && !Arr::contains($connection->databases, $this->name)) {
            throw new ConnectionException(
                $connection->databases === []
                    ? "The connection does not say which database it is for, so nothing ran. If this is the right one, name it in the Connection:\n\n  database: " . var_export($this->name, true) . ','
                    : "This is the database {$this->name}, and the connection is for " . Str::join($connection->databases, ' or ') . '. Nothing ran on it.'
            );
        }

        match ($this->target->engine) {
            Engine::MariaDB => $this->setMariaDb(!Arr::contains($off, Rule::StrictMode)),
            Engine::PostgreSQL => $this->setPostgreSql($policy->searchPath),
        };
    }

    /**
     * Runs one statement of the runner's own, with a value for each `?` in it.
     *
     * @internal
     */
    public function run(string $sql, int|string|null ...$values): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute(Arr::values($values));

        return $statement;
    }

    /**
     * Runs one statement of a migration, with each value in its own type.
     *
     * @internal
     */
    public function execute(PreparedStatement $statement): PDOStatement
    {
        $prepared = $statement->bindTo($this->pdo->prepare($statement->sql));
        $prepared->execute();

        return $prepared;
    }

    private function setMariaDb(bool $strict): void
    {
        // All of sql_mode, since other parts of it change how a statement is read. It is MariaDB's own but
        // for STRICT_TRANS_TABLES, which on a table with no transactions looks at the first row alone.
        $mode = ($strict ? 'STRICT_ALL_TABLES,' : '') . 'ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

        // A view keeps the collation of the connection that creates it. With another than the application's,
        // a LIKE of the application over it fails (1267), so the one the project chose stays.
        $collation = $this->ask('SELECT @@collation_connection');
        $names = Str::startsWith($collation, 'utf8mb4_') ? "utf8mb4 COLLATE {$collation}" : 'utf8mb4';

        // One limit is for the lock of a table and the other for a row's. Neither has a value for none, so
        // that is the highest each takes: a year, and three.
        $table = $this->lockTimeout->seconds ?? 31536000;
        $row = $this->lockTimeout->seconds ?? 100000000;

        $this->run(
            "SET NAMES {$names}, autocommit = 1, sql_mode = '{$mode}', "
            . "lock_wait_timeout = {$table}, innodb_lock_wait_timeout = {$row}, "
            . 'idle_transaction_timeout = ' . self::IDLE_TRANSACTION . ', wait_timeout = ' . self::IDLE_SESSION
        );
    }

    /** @param list<string> $path */
    private function setPostgreSql(array $path): void
    {
        $this->run(
            "SELECT set_config('client_encoding', 'UTF8', false), set_config('standard_conforming_strings', 'on', false), "
            . "set_config('search_path', COALESCE(?, current_setting('search_path')), false), set_config('lock_timeout', ?, false), "
            . "set_config('idle_in_transaction_session_timeout', ?, false), set_config('idle_session_timeout', ?, false)",
            $path === [] ? null : Str::join(Arr::map($path, $this->target->dialect->quoteSingleIdentifier(...)), ', '),
            // Nought is no limit here.
            ($this->lockTimeout->seconds ?? 0) . 's',
            self::IDLE_TRANSACTION . 's',
            self::IDLE_SESSION . 's'
        );
    }

    /** The one value a query gives, as text. */
    private function ask(string $sql): string
    {
        return (string) $this->run($sql)->fetchColumn();
    }

    /** The server the connection is to, with its names read and its UUIDs kept as the policy says. */
    private static function target(PDO $pdo, Policy $policy): Target
    {
        try {
            $server = new Target(Dialect::fromPdo($pdo));
        } catch (InvalidArgumentException|UnsupportedTargetException $error) {
            throw new UnsupportedTargetException(Target::SERVERS . ', and this server is neither.', previous: $error);
        }

        $ours = $policy->targets[$server->engine->value]
            ?? throw new UnsupportedTargetException("The connection is to {$server->engine->name}, and the policy has no version of it. targets() takes one.");

        return $ours->dialect instanceof MariaDbDialect
            ? new Target(new MariaDbDialect($server->dialect->version, $ours->dialect->schemas, $ours->dialect->uuids))
            : $server;
    }
}
