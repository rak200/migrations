<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use function file_get_contents;
use function glob;
use function preg_match;

/** The processes of the system, as Linux shows them. Elsewhere there are none to see. */
final readonly class Processes
{
    /**
     * @return list<int> the numbers of the ones that a process started, and that are not over
     *
     * @phpstan-impure
     */
    public static function startedBy(int $parent): array
    {
        $children = [];

        foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
            // One can end meanwhile.
            if (preg_match('~^(\d+) .*\) [^Z] (\d+) ~s', (string) @file_get_contents($file), $found) === 1 && (int) $found[2] === $parent) {
                $children[] = (int) $found[1];
            }
        }

        return $children;
    }

    /**
     * The letter of the state of a process, such as `T` for one that is stopped, or an empty text when it is gone.
     *
     * @phpstan-impure
     */
    public static function state(int $process): string
    {
        return preg_match('~\) (\w) ~', (string) @file_get_contents("/proc/{$process}/stat"), $found) === 1 ? $found[1] : '';
    }
}
