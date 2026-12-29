<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use PDO;
use PDOException;
use Rak200\Migrations\Exception\BusyException;
use Rak200\Utils\Arr;
use Rak200\Utils\Hash;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;

/**
 * The lock that one run at a time has.
 *
 * The server keeps it for the session that took it, and frees it when that session ends, however it
 * ends. It is an advisory lock: it stops another run, and nothing else.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class RunLock
{
    /** The number of the lock on PostgreSQL, from the digits of its name. */
    private const string NUMBER = "('x' || ?)::bit(64)::bigint";

    /**
     * The row of the session is there for its own user, and for one with the `PROCESS` privilege. Only the
     * start of the statement is asked for, since all of it can be megabytes of rows.
     */
    private const string MARIADB = <<<'SQL'
        SELECT l.session, p.user, p.host, p.id IS NOT NULL AS shown, LEFT(p.info, 1000) AS `sql`, p.query_id AS statement, p.time_ms / 1000 AS seconds, p.state LIKE 'Waiting for%lock' AS waits
        FROM (SELECT IS_USED_LOCK(?) AS session) l
        LEFT JOIN information_schema.processlist p ON p.id = l.session
        WHERE l.session IS NOT NULL
        SQL;

    private const string POSTGRESQL = <<<'SQL'
        SELECT l.pid AS session, a.usename AS user, host(a.client_addr) AS host, a.state IS NOT NULL AS shown, CASE WHEN a.state = 'active' THEN LEFT(a.query, 1000) END AS sql,
            a.query_start::text AS statement, EXTRACT(EPOCH FROM clock_timestamp() - a.query_start) AS seconds,
            EXISTS (SELECT 1 FROM pg_locks w WHERE w.pid = l.pid AND NOT w.granted) AS waits
        FROM pg_locks l
        JOIN pg_stat_activity a ON a.pid = l.pid
        WHERE l.locktype = 'advisory' AND l.granted AND l.objsubid = 1
            AND l.database = (SELECT oid FROM pg_database WHERE datname = current_database())
            AND ((l.classid::bigint << 32) | l.objid::bigint) = ('x' || ?)::bit(64)::bigint
        SQL;

    /** Whether the project turned {@see Rule::OneRun} off, so that no run takes it. */
    public bool $isOff;

    /** What the server knows it by, which is the same for every run with this history, and for no other. */
    private string $name;

    /** The history, which the runner writes to between the statements of the migrations. */
    private string $history;

    /** It asks the server nothing yet. */
    public function __construct(private Database $database, Policy $policy)
    {
        $this->isOff = Arr::contains($policy->off($database->environment), Rule::OneRun);
        $this->history = new HistoryTable($database, $policy)->name;

        // A name has up to 64 characters on MariaDB, and is a number of 64 bits on PostgreSQL. The database is
        // in the first, since such a lock is of the whole server there.
        $digits = Str::sub(Hash::sha256($this->history), 0, 16);
        $this->name = $database->target->engine === Engine::MariaDB ? "rak200/migrations {$digits}" : $digits;
    }

    /**
     * Takes the lock, or fails at once. What a run decides by, such as the history, is read after it.
     *
     * @param string $so what the message says that did not happen
     *
     * @throws BusyException when another run has it
     */
    public function take(string $so = 'nothing ran'): void
    {
        if ($this->isOff) {
            return;
        }

        $taken = $this->database->run(match ($this->database->target->engine) {
            Engine::MariaDB => 'SELECT GET_LOCK(?, 0)',
            Engine::PostgreSQL => 'SELECT pg_try_advisory_lock(' . self::NUMBER . ')',
        }, $this->name)->fetchColumn();

        if (!$taken) {
            throw $this->busy($so);
        }
    }

    /**
     * What to throw where another run is going on. It says whose that one is.
     *
     * @param string $so what the message says that did not happen
     */
    public function busy(string $so = 'nothing ran'): BusyException
    {
        $run = $this->holder();

        return new BusyException(
            "Another run is going on in {$this->database->name}, so {$so}. "
            . ($run === null ? 'It has just ended.' : "It is of {$run->owner()}.")
        );
    }

    /** Frees the lock. The end of the session does too. */
    public function release(): void
    {
        if ($this->isOff) {
            return;
        }

        try {
            $this->database->run(match ($this->database->target->engine) {
                Engine::MariaDB => 'SELECT RELEASE_LOCK(?)',
                Engine::PostgreSQL => 'SELECT pg_advisory_unlock(' . self::NUMBER . ')',
            }, $this->name);
        } catch (PDOException) {
            // The session is gone, and the lock with it.
        }
    }

    /**
     * The run that has the lock now, or null when none has.
     *
     * @phpstan-impure it can be another one each time
     */
    public function holder(): ?Run
    {
        /** @var list<array{session: int, user: ?string, host: ?string, shown: bool|int, sql: ?string, statement: null|int|string, seconds: null|string, waits: null|bool|int}> $rows */
        $rows = $this->database->run(match ($this->database->target->engine) {
            Engine::MariaDB => self::MARIADB,
            Engine::PostgreSQL => self::POSTGRESQL,
        }, $this->name)->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return null;
        }

        $row = $rows[0];
        $sql = $row['sql'] === null || $this->isOwn($row['sql']) ? null : $row['sql'];

        return new Run(
            $row['session'],
            $row['user'] === null ? null : Printable::text($row['user']),
            // MariaDB gives the port too, which says nothing to a person.
            $row['host'] === null ? null : Printable::text(Regex::replace('~:\d+$~D', '', $row['host'])),
            (bool) $row['shown'],
            $sql,
            $sql === null ? null : (string) $row['statement'],
            (float) $row['seconds'],
            $sql !== null && $row['waits']
        );
    }

    /**
     * Whether it is a statement of the runner's, and not of a migration: what it writes to the history,
     * and the ends of a transaction. Stopped there, a run would not record what it did.
     */
    private function isOwn(string $sql): bool
    {
        return Str::contains($sql, $this->history)
            || Regex::matches('~^(?:BEGIN|START TRANSACTION|COMMIT|ROLLBACK|SHOW WARNINGS)$~Di', $sql);
    }
}
