<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use RuntimeException;

use function array_map;
use function fclose;
use function fgets;
use function is_resource;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function stream_get_contents;
use function stream_select;

/** A command in a process of its own, which a test follows, and can end at any moment. */
final class RunningCommand
{
    /** @var null|resource */
    private $process;

    /** @var list<resource> what it reads, and its two outputs */
    private array $pipes = [];

    /** @param list<string> $command */
    public function __construct(array $command)
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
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

        $rest = [(string) stream_get_contents($this->pipes[1]), (string) stream_get_contents($this->pipes[2])];
        array_map(fclose(...), $this->pipes);
        $code = proc_close($this->process);
        $this->process = null;

        return [$code, ...$rest];
    }
}
