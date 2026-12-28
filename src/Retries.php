<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use PDO;
use PDOException;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
use Rak200\Utils\Regex;
use Throwable;

use function hrtime;
use function sleep;

/**
 * Runs what can wait for a lock, and runs it again when the wait was given up and nothing was left.
 *
 * While a change waits for the lock of a table, everything that comes after it waits too. So it gives
 * up soon, lets the others pass, and comes back.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Retries
{
    /** How long to let the others pass before each new try, in seconds. */
    private const array PAUSES = [1, 2, 4];

    /** What took longer than this is not tried again, in seconds, since all of it would be done again. */
    private const int SOON = 5;

    /**
     * How the server says that it ended a wait: at the limit, or since two sessions waited for each other.
     * MariaDB gives a number, and PostgreSQL its SQLSTATE.
     */
    private const array ENDED = [1205, 1213, '55P03', '40P01'];

    /** MariaDB's number for the warning of rows that stay, in a table with no transactions. */
    private const int STAYED = 1196;

    /** What reads and writes rows on MariaDB. */
    private const string MARIADB_ROWS = '~^ ?(?:DELETE|INSERT|LOAD (?:DATA|XML)|REPLACE|SELECT|UPDATE|WITH)\b~i';

    /** What else MariaDB does whole or not at all, when it is about one thing. Of all others it can leave a part. */
    private const string MARIADB_WHOLE = '~^ ?(?:(?:ALTER|CREATE|DROP|RENAME|SET|TRUNCATE)\b|(?:GRANT|REVOKE)\b.* ON .* (?:FROM|TO) [^,]*$)~i';

    /**
     * What MariaDB can leave a part of all the same: a list, which it goes through one by one, a database with
     * its tables, and what `CREATE OR REPLACE` drops first.
     */
    private const string MARIADB_PARTS = '~^ ?(?:(?:DROP (?:TEMPORARY )?(?:SEQUENCE|TABLES?|VIEW)|(?:ALTER|CREATE|DROP|RENAME) (?:ROLE|USER))\b.*,|DROP (?:DATABASE|SCHEMA)\b|CREATE OR REPLACE (?:TEMPORARY )?(?:DATABASE|ROLE|SCHEMA|SEQUENCE|TABLE|USER)\b)~i';

    /**
     * What PostgreSQL can leave a part of outside a transaction: what commits as it goes. An index that
     * failed to be made `CONCURRENTLY` stays, and is not valid.
     */
    private const string POSTGRESQL_PARTS = '~^ ?(?:CALL|DO|DROP DATABASE)\b|\bCONCURRENTLY\b~i';

    /** @var Closure(int): mixed */
    private Closure $pause;

    /** @var Closure(): float */
    private Closure $clock;

    /**
     * Takes where to say that something is tried again.
     *
     * @param Closure(string): void    $say
     * @param null|Closure(int): mixed $pause lets some seconds pass
     * @param null|Closure(): float    $clock gives a time in seconds
     */
    public function __construct(
        private Database $database,
        private Closure $say,
        ?Closure $pause = null,
        ?Closure $clock = null
    ) {
        $this->pause = $pause ?? sleep(...);
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * Runs a statement by itself, and again when it gave up.
     *
     * @throws PDOException when it failed, or gave up each time
     */
    public function statement(PreparedStatement $statement): void
    {
        $work = fn () => $this->database->execute($statement);

        $this->run(
            // Only the end of a transaction tells, for every table, that rows of it stay.
            $this->isOfRows($this->outline($statement)) ? fn () => $this->whole($work) : $work,
            fn (): bool => $this->leftNothing($statement)
        );
    }

    /**
     * Runs work in a transaction, and all of it again when one of its statements gave up.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws Throwable what the work threw, when it failed or gave up each time. All of it is undone
     */
    public function transaction(Closure $work): mixed
    {
        return $this->run(fn () => $this->whole($work), fn (): bool => !$this->hasLeftRows());
    }

    /**
     * Whether a statement that failed just now, by itself, left nothing for sure.
     *
     * @throws PDOException when the server does not say, as the connection is lost
     */
    public function leftNothing(PreparedStatement $statement): bool
    {
        $text = $this->outline($statement);

        return match (true) {
            $this->database->target->engine === Engine::PostgreSQL => !Regex::matches(self::POSTGRESQL_PARTS, $text),
            $this->isOfRows($text) => !$this->hasLeftRows(),
            default => Regex::matches(self::MARIADB_WHOLE, $text) && !Regex::matches(self::MARIADB_PARTS, $text),
        };
    }

    /**
     * Whether rows stay of the transaction that was undone just now, in a table with no transactions.
     *
     * @throws PDOException when the server does not say, as the connection is lost
     */
    public function hasLeftRows(): bool
    {
        if ($this->database->target->engine === Engine::PostgreSQL) {
            return false;
        }

        /** @var list<array{Code: int}> $warnings */
        $warnings = $this->database->run('SHOW WARNINGS')->fetchAll(PDO::FETCH_ASSOC);

        // After a deadlock, the ones of the statement are there too, and a full list can have no room for it.
        return Arr::count($warnings) >= Database::WARNINGS || Iter::any($warnings, static fn (array $warning): bool => $warning['Code'] === self::STAYED);
    }

    /** Whether the server ended the wait for a lock. */
    public static function gaveUp(?Throwable $error): bool
    {
        return $error instanceof PDOException
            && (Arr::contains(self::ENDED, $error->errorInfo[0] ?? null) || Arr::contains(self::ENDED, $error->errorInfo[1] ?? null));
    }

    /**
     * @template T
     *
     * @param Closure(): T    $work
     * @param Closure(): bool $leftNothing whether it did, when it failed
     * @param list<int>       $pauses      the ones before the tries that are left
     *
     * @return T
     */
    private function run(Closure $work, Closure $leftNothing, array $pauses = self::PAUSES): mixed
    {
        $began = ($this->clock)();

        try {
            return $work();
        } catch (PDOException $error) {
            // To do again what left a part would add the same rows twice.
            if ($pauses === [] || !self::gaveUp($error) || ($this->clock)() - $began > self::SOON || !$leftNothing()) {
                throw $error;
            }
        }

        ($this->say)("Another session has a lock that it needs, so it gave up. It tries again in {$pauses[0]} s.\n");
        ($this->pause)($pauses[0]);

        return $this->run($work, $leftNothing, Arr::slice($pauses, 1));
    }

    /**
     * Does work in a transaction, and undoes it when it fails.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function whole(Closure $work): mixed
    {
        $pdo = $this->database->pdo;
        $pdo->beginTransaction();

        try {
            $result = $work();
            $pdo->commit();

            return $result;
        } catch (Throwable $error) {
            try {
                $pdo->rollBack();
            } catch (Throwable) {
                // The transaction is over already, or the whole session is.
            }

            throw $error;
        }
    }

    /** The words of a statement, without the settings that MariaDB takes for it alone. */
    private function outline(PreparedStatement $statement): string
    {
        return Regex::replace('~^ ?SET STATEMENT .*? FOR ~i', '', DropGuard::outline($statement->sql, $this->database->target->engine));
    }

    /** Whether it is one that reads or writes rows on MariaDB. */
    private function isOfRows(string $outline): bool
    {
        return $this->database->target->engine === Engine::MariaDB && Regex::matches(self::MARIADB_ROWS, $outline);
    }
}
