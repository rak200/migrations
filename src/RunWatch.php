<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use PDO;
use PDOException;
use Rak200\Utils\Arr;
use Rak200\Utils\Str;

use function min;
use function usleep;

/**
 * Says what a run is doing on the server, until it ends.
 *
 * It asks from a session of its own. PHP stands still while a statement runs, so the run cannot say by
 * itself that it waits.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class RunWatch
{
    /** How often it looks, in microseconds. */
    private const int INTERVAL = 500000;

    /** The longest time with nothing said of a statement, in seconds. */
    private const int SILENCE = 60;

    /** MariaDB's number for the error of a user without the privilege that a table asks for. */
    private const int NOT_ALLOWED = 1227;

    /**
     * MariaDB says who has the lock of a row, and not who has a table's. That is most often a session with a
     * transaction open. The first three are to tell one from the other.
     */
    private const string MARIADB = <<<'SQL'
        SELECT
            (SELECT GROUP_CONCAT(DISTINCT b.trx_mysql_thread_id ORDER BY b.trx_mysql_thread_id)
                FROM information_schema.innodb_lock_waits w
                JOIN information_schema.innodb_trx r ON r.trx_id = w.requesting_trx_id
                JOIN information_schema.innodb_trx b ON b.trx_id = w.blocking_trx_id
                WHERE r.trx_mysql_thread_id = me.id) AS blockers,
            (SELECT GROUP_CONCAT(t.trx_mysql_thread_id ORDER BY t.trx_started, t.trx_mysql_thread_id)
                FROM information_schema.innodb_trx t
                WHERE t.trx_mysql_thread_id <> me.id) AS transactions,
            (SELECT COUNT(DISTINCT r.trx_mysql_thread_id)
                FROM information_schema.innodb_lock_waits w
                JOIN information_schema.innodb_trx r ON r.trx_id = w.requesting_trx_id
                JOIN information_schema.innodb_trx b ON b.trx_id = w.blocking_trx_id
                WHERE b.trx_mysql_thread_id = me.id)
            + (SELECT COUNT(*)
                FROM information_schema.processlist p
                WHERE p.id <> me.id AND p.state LIKE 'Waiting for%lock' AND p.time_ms < me.time_ms) AS behind
        FROM information_schema.processlist me
        WHERE me.id = ?
        SQL;

    private const string POSTGRESQL = <<<'SQL'
        SELECT
            (SELECT string_agg(DISTINCT b::text, ',') FROM unnest(pg_blocking_pids(a.pid)) b) AS blockers,
            NULL AS transactions,
            (SELECT COUNT(DISTINCT w.pid) FROM pg_locks w WHERE NOT w.granted AND a.pid = ANY(pg_blocking_pids(w.pid))) AS behind
        FROM pg_stat_activity a
        WHERE a.pid = ?
        SQL;

    /** @var Closure(int): mixed */
    private Closure $pause;

    /**
     * Takes where to write.
     *
     * @param Closure(string): void    $out
     * @param null|Closure(int): mixed $pause lets some microseconds pass, and gives false to end before the run does
     */
    public function __construct(
        private Database $database,
        private RunLock $lock,
        private Closure $out,
        ?Closure $pause = null
    ) {
        $this->pause = $pause ?? usleep(...);
    }

    /** Follows the run that is going on now, if there is one. */
    public function follow(): void
    {
        $run = $this->lock->holder();

        if ($run === null) {
            ($this->out)("No run is going on in {$this->database->name}.\n");

            return;
        }

        ($this->out)("The run is of {$run->owner()}.\n" . ($run->isShown ? '' : "The server does not show this user what it executes.\n"));
        $this->statements($run, "\n", '  ');
        ($this->out)("\nThe run ended.\n");
    }

    /**
     * Follows the run that it is beside, which has begun or is about to. The run says the rest itself, so
     * this says its statements alone, to go under the name of a migration.
     */
    public function beside(): void
    {
        do {
            $run = $this->lock->holder();
        } while ($run === null && ($this->pause)(self::INTERVAL) !== false);

        if ($run !== null) {
            $this->statements($run, '  ', '    ');
        }
    }

    /**
     * Says how each statement of a run goes, until the run ends.
     *
     * @param string $first  what comes before a statement
     * @param string $indent what comes before each line on how it goes
     */
    private function statements(Run $run, string $first, string $indent): void
    {
        $session = $run->session;
        $statement = null;
        $due = null;

        while ($run?->session === $session) {
            $due = $run->statement === $statement ? $due : null;

            // It says nothing of a statement in its first second, so the quick ones pass in silence.
            if ($run->sql !== null && $run->seconds >= ($due ?? 1.0)) {
                ($this->out)(($due === null ? "{$first}{$run->summary()}\n" : '') . "{$indent}{$this->line($run)}\n");
                $due = $run->seconds + min($run->seconds, self::SILENCE);
            }

            $statement = $run->statement;
            $run = ($this->pause)(self::INTERVAL) === false ? null : $this->lock->holder();
        }
    }

    /** How a statement goes, with the sessions before and behind it when the server says them. */
    private function line(Run $run): string
    {
        $queue = $this->queue($run);
        $blockers = $queue['blockers'] ?? null;
        $waits = $run->waits || $blockers !== null;
        $transactions = $waits && $blockers === null ? $queue['transactions'] ?? null : null;

        return Str::join([
            "{$run->time()}: " . ($waits ? 'waiting for a lock.' : 'running.'),
            ...($blockers === null ? [] : ['Sessions that block it: ' . self::sessions($blockers) . '.']),
            ...($transactions === null ? [] : ['Sessions with a transaction open, the oldest first: ' . self::sessions($transactions) . '.']),
            ...($queue === null ? [] : ["Sessions that wait behind it: {$queue['behind']}."]),
        ], ' ');
    }

    /** @return null|array{blockers: ?string, transactions: ?string, behind: int} */
    private function queue(Run $run): ?array
    {
        try {
            /** @var list<array{blockers: ?string, transactions: ?string, behind: int}> $rows */
            $rows = $this->database->run(match ($this->database->target->engine) {
                Engine::MariaDB => self::MARIADB,
                Engine::PostgreSQL => self::POSTGRESQL,
            }, $run->session)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            // Without the PROCESS privilege, MariaDB says it of no session.
            return ($error->errorInfo[1] ?? null) === self::NOT_ALLOWED ? null : throw $error;
        }

        return $rows[0] ?? null;
    }

    /** The first three numbers of a list, and how many more there are. */
    private static function sessions(string $list): string
    {
        $numbers = Str::split($list, ',');
        $more = Arr::count($numbers) - 3;

        return Str::join(Arr::slice($numbers, 0, 3), ', ') . ($more > 0 ? " and {$more} more" : '');
    }
}
