<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use RuntimeException;

use function array_map;
use function fclose;
use function fgets;
use function fread;
use function fwrite;
use function is_resource;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function stream_get_contents;
use function stream_select;

/** A command in a process of its own, which a test follows, and can end at any moment. */
final class RunningCommand
{
    /** @var null|resource */
    private $process;

    /** @var list<resource> what it reads, and its two outputs */
    private array $pipes = [];

    /**
     * @param list<string> $command
     * @param bool         $hasTerminal whether it has a terminal. What it prints is then all in one output, with
     *                                  what is typed there, and each line ends in `\r\n`
     */
    public function __construct(array $command, bool $hasTerminal = false)
    {
        $process = proc_open($command, $hasTerminal ? [['pty'], ['pty'], ['pty']] : [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->process = $process === false ? throw new RuntimeException('It did not start.') : $process;

        foreach ($pipes as $pipe) {
            $this->pipes[] = is_resource($pipe) ? $pipe : throw new RuntimeException('It has no outputs.');
        }
    }

    /** The next line that it prints, or an empty text when it ends, or prints none in 10 s. */
    public function line(): string
    {
        $read = [$this->pipes[1]];
        $none = null;

        return stream_select($read, $none, $none, 10) === 1 ? (string) fgets($this->pipes[1]) : '';
    }

    /** What it prints up to a text that may not end a line. It stops at its end too, or when it prints nothing in 10 s. */
    public function until(string $text): string
    {
        $said = '';
        $none = null;

        while (!str_contains($said, $text)) {
            $read = [$this->pipes[1]];
            // Where the other side of a terminal is closed, reading it fails.
            $part = stream_select($read, $none, $none, 10) === 1 ? (string) @fread($this->pipes[1], 8192) : '';

            if ($part === '') {
                break;
            }

            $said .= $part;
        }

        return $said;
    }

    /** Types a line for it to read. */
    public function type(string $line): void
    {
        fwrite($this->pipes[0], "{$line}\n");
    }

    /** @return list<int> the numbers of the processes that it started, and that are not over */
    public function children(): array
    {
        return $this->process === null ? [] : Processes::startedBy(proc_get_status($this->process)['pid']);
    }

    /** Ends it at once, with nothing that it could still do. */
    public function kill(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process, 9);
        }
    }

    public function isRunning(): bool
    {
        return $this->process !== null && proc_get_status($this->process)['running'];
    }

    /**
     * Waits for its end.
     *
     * @return array{int, string, string} its exit code, and what is left to read of each output
     */
    public function end(): array
    {
        if ($this->process === null) {
            return [-1, '', ''];
        }

        // As in until().
        $rest = [(string) @stream_get_contents($this->pipes[1]), (string) @stream_get_contents($this->pipes[2])];
        array_map(fclose(...), $this->pipes);
        $code = proc_close($this->process);
        $this->process = null;

        return [$code, ...$rest];
    }
}
