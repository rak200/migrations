<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;

use function fclose;
use function fgets;
use function fopen;
use function function_exists;
use function fwrite;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function stream_select;
use function usleep;

/**
 * The `watch` that `migrate` and `down` have beside them, in a process of its own.
 *
 * It starts before they connect. One that starts later has the connection too, and when the runner is
 * killed, its lock stays for as long as that process lives.
 *
 * The input of the process is all that goes between the two. A line in it says that the run begins, and
 * its end says that the run is over, or that the runner is gone.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class WatchProcess
{
    /** How often it looks whether the process is over, in microseconds. */
    private const int INTERVAL = 10000;

    /** How many times it looks before it ends the process itself: 1 s. */
    private const int LOOKS = 100;

    /** The number of SIGKILL, which no process can put off. */
    private const int KILL = 9;

    private bool $isTold = false;

    /**
     * @param resource            $process
     * @param resource            $input
     * @param Closure(int): mixed $pause
     */
    private function __construct(private $process, private $input, private readonly Closure $pause) {}

    /**
     * Starts it, and gives null where it cannot start. That is no reason to stop a run.
     *
     * @param list<string>             $command
     * @param null|string              $folder  where it starts, or null for the current folder
     * @param null|Closure(int): mixed $pause   lets some microseconds pass, in the place of `usleep()`
     */
    public static function start(array $command, ?string $folder = null, ?Closure $pause = null): ?self
    {
        $pipes = [];

        // It writes where this process does. Its errors go nowhere, since this one says the same: both
        // read the files of the project, which can use something that PHP deprecates. And a server can
        // have proc_open() turned off.
        $process = function_exists('proc_open') ? @proc_open($command, [0 => ['pipe', 'r'], 2 => ['null']], $pipes, $folder) : false;

        return $process === false ? null : new self($process, $pipes[0], $pause ?? usleep(...));
    }

    /** Tells it that the run begins. After the first time, this does nothing. */
    public function begin(): void
    {
        if (!$this->isTold) {
            $this->isTold = true;
            // It can be gone, and the run goes on without it.
            @fwrite($this->input, "\n");
        }
    }

    /** Ends it, and waits until it is over. */
    public function end(): void
    {
        fclose($this->input);

        for ($looks = 0; proc_get_status($this->process)['running']; ++$looks) {
            // One that was told closes its session on the server first, unless the server does not answer.
            if (!$this->isTold || $looks === self::LOOKS) {
                proc_terminate($this->process, self::KILL);

                break;
            }

            ($this->pause)(self::INTERVAL);
        }

        proc_close($this->process);
    }

    /**
     * Waits, in that process, for the run to begin. It gives what lets some microseconds pass and says
     * whether the run can still be there, or null when no run began.
     *
     * @param string $input the path of its input, such as `php://stdin`
     *
     * @return null|Closure(int): bool
     */
    public static function wait(string $input): ?Closure
    {
        $in = @fopen($input, 'r');

        return $in === false || fgets($in) === false ? null : static function (int $microseconds) use ($in): bool {
            $read = [$in];
            $none = null;

            // Nothing more is written there, so all there is to read is its end.
            return stream_select($read, $none, $none, 0, $microseconds) === 0;
        };
    }
}
