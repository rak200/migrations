<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * How a command ended, as the number that a script reads.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum ExitCode: int
{
    /** It is done, or there was nothing to do. */
    case Done = 0;

    /** It failed, or was refused. */
    case Failed = 1;

    /** It was typed wrong, and nothing ran. */
    case Usage = 2;

    /** Migrations are pending, and nothing keeps a run from applying them. Only `status --check` ends so. */
    case Pending = 3;

    /** Another session of the database is in the way, and nothing is half done: worth another try. */
    case Busy = 4;
}
