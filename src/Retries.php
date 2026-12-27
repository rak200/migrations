<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
use Rak200\Utils\Regex;
use Throwable;

use function hrtime;
use function sleep;

/**
 * Runs what can wait for a lock, and runs it again when the wait was given up.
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

    /**
     * The statements that are done whole or not at all. A procedure or a block can commit a part of what it
     * does, and what PostgreSQL does CONCURRENTLY can leave an index that is not valid.
     */
    private const string WHOLE = '~^ ?(?:ALTER|CREATE|DROP|RENAME|TRUNCATE|INSERT|REPLACE|UPDATE|DELETE|WITH)\b(?!.*\bCONCURRENTLY\b)~i';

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
     * Runs a statement outside a transaction, and again when it gave up.
     *
     * @throws PDOException when it failed, or gave up each time
     */
    public function statement(PreparedStatement $statement): PDOStatement
    {
        $isWhole = Regex::matches(self::WHOLE, DropGuard::outline($statement->sql, $this->database->target->engine));

        return $this->run(fn (): PDOStatement => $this->database->execute($statement), $isWhole ? self::PAUSES : []);
    }

    /**
     * Runs work in a transaction, and all of it again when one of its statements gave up.
     *
     * @param Closure(): void $work
     *
     * @throws Throwable what the work threw, when it failed or gave up each time. All of it is undone
     */
    public function transaction(Closure $work): void
    {
        $this->run(function () use ($work): void {
            $pdo = $this->database->pdo;
            $pdo->beginTransaction();

            try {
                $work();
                $pdo->commit();
            } catch (Throwable $error) {
                try {
                    $pdo->rollBack();
                } catch (PDOException) {
                    // The transaction is over already, or the whole session is.
                }

                throw $error;
            }
        }, self::PAUSES);
    }

    /** Whether the server ended the wait for a lock, so that the statement did nothing. */
    public static function gaveUp(PDOException $error): bool
    {
        return Arr::contains(self::ENDED, $error->errorInfo[0] ?? null) || Arr::contains(self::ENDED, $error->errorInfo[1] ?? null);
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     * @param list<int>    $pauses the ones before the tries that are left
     *
     * @return T
     */
    private function run(Closure $work, array $pauses): mixed
    {
        $began = ($this->clock)();

        try {
            return $work();
        } catch (PDOException $error) {
            if ($pauses === [] || !self::gaveUp($error) || ($this->clock)() - $began > self::SOON || $this->hasLeftRows()) {
                throw $error;
            }
        }

        ($this->say)("Another session has a lock that it needs, so it gave up. It tries again in {$pauses[0]} s.\n");
        ($this->pause)($pauses[0]);

        return $this->run($work, Arr::slice($pauses, 1));
    }

    /** Whether something of what gave up is there still. To do it again would add the same rows twice. */
    private function hasLeftRows(): bool
    {
        if ($this->database->target->engine === Engine::PostgreSQL) {
            return false;
        }

        /** @var list<array{Code: int}> $warnings */
        $warnings = $this->database->run('SHOW WARNINGS')->fetchAll(PDO::FETCH_ASSOC);

        return Iter::any($warnings, static fn (array $warning): bool => $warning['Code'] === self::STAYED);
    }
}
