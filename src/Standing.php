<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * Where a migration stands on a database. Its value is the word that `status` prints.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Standing: string
{
    /** It ran, and its file gives the same SQL, or one that the project accepts in its place. */
    case Applied = 'applied';

    /** It has not run, or what it did was undone. */
    case Pending = 'pending';

    /** It is pending, and one with a later version ran before it. */
    case Late = 'late';

    /** It is pending, and its SQL is that of one that ran and has no file any more. */
    case Renamed = 'renamed';

    /** It ran, and its file was edited since and gives other SQL. */
    case Edited = 'edited';

    /** It ran, and gives other SQL now, though nobody edited its file. */
    case Changed = 'changed';

    /** It ran, and has no file. */
    case Missing = 'missing';

    /** A run is at it now. */
    case Running = 'running';

    /** It stopped halfway, and a part of it is there, or can be. */
    case Stopped = 'stopped';

    /** Whether the database has nothing of it yet: it is pending, late or renamed. */
    public function isPending(): bool
    {
        return match ($this) {
            self::Pending, self::Late, self::Renamed => true,
            default => false,
        };
    }
}
