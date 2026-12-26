<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use PDOException;

use function usleep;

/**
 * Stops the run that is going on, by stopping its statement on the server.
 *
 * The end of the runner's process does not do that: the server can go on with the statement, and then
 * change the table.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class RunCancel
{
    /** How often it looks, in microseconds. */
    private const int INTERVAL = 100000;

    /** How many times it looks for a statement to stop, and then for the end of the run: 10 s of each. */
    private const int LOOKS = 100;

    /** MariaDB's number for the error of a statement that is over. */
    private const int NO_SUCH_STATEMENT = 1957;

    /** @var Closure(int): mixed */
    private Closure $pause;

    /**
     * Takes where to write.
     *
     * @param Closure(string): void    $out   what was stopped
     * @param Closure(string): void    $err   why nothing was
     * @param null|Closure(int): mixed $pause lets some microseconds pass
     */
    public function __construct(
        private Database $database,
        private RunLock $lock,
        private Closure $out,
        private Closure $err,
        ?Closure $pause = null
    ) {
        $this->pause = $pause ?? usleep(...);
    }

    /** Stops the statement, waits for the run to end, and says how it went. */
    public function stop(): ExitCode
    {
        $run = $this->lock->holder();
        $before = null;
        $stopped = null;

        if ($run === null) {
            ($this->out)("No run is going on in {$this->database->name}, so nothing was stopped.\n");

            return ExitCode::Done;
        }

        for ($looks = 0; $looks < self::LOOKS; ++$looks) {
            // Twice in a row, since a session that is ending is not shown either.
            if (!$run->isShown && $before?->isShown === false && $stopped === null) {
                ($this->err)("The run is of {$run->owner()}, and only its own user can stop it, or an administrator of the server.\n");

                return ExitCode::Failed;
            }

            // A run that goes on to another statement has that one stopped too.
            if ($run->sql !== null && $run->statement !== $stopped) {
                try {
                    $isTold = $this->tell($run);
                } catch (PDOException $error) {
                    ($this->err)("The server did not stop the run, which is of {$run->owner()}. It says: {$error->getMessage()}\n");

                    return ExitCode::Failed;
                }

                if ($isTold) {
                    ($this->out)("Stopping after {$run->time()}: {$run->summary()}\n");
                    $stopped = $run->statement;
                    $looks = 0;
                }
            }

            ($this->pause)(self::INTERVAL);
            $before = $run;
            $run = $this->lock->holder();

            if ($run?->session !== $before->session) {
                ($this->out)($stopped === null ? "The run ended by itself, and nothing was stopped.\n" : "The run ended.\n");

                return ExitCode::Done;
            }
        }

        ($this->err)(
            $stopped === null
                ? "The run is of {$run->owner()}, and executes nothing that can be stopped now. The server ends a session that does nothing, after 10 minutes at the most.\n"
                : "The server was told to stop it, and has not ended it yet. To undo what a statement did can take as long as it took.\n"
        );

        return ExitCode::Busy;
    }

    /** Tells the server to stop that statement, and not one that came after it. */
    private function tell(Run $run): bool
    {
        if ($this->database->target->engine === Engine::PostgreSQL) {
            return (bool) $this->database->run(
                "SELECT pg_cancel_backend(pid) FROM pg_stat_activity WHERE pid = ? AND state = 'active' AND query_start = ?::timestamptz",
                $run->session,
                $run->statement
            )->fetchColumn();
        }

        try {
            // SOFT leaves whole what MariaDB cannot stop halfway, such as an index that is being repaired.
            $this->database->run("KILL SOFT QUERY ID {$run->statement}");
        } catch (PDOException $error) {
            return ($error->errorInfo[1] ?? null) === self::NO_SUCH_STATEMENT ? false : throw $error;
        }

        return true;
    }
}
