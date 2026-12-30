<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * A rule of policy. Each one is on, unless the project turns it off in its {@see Policy}.
 *
 * What keeps the run itself sound is no rule of policy, and nothing turns it off.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Rule
{
    /** A migration drops, renames and truncates nothing. In production, `down` runs nothing that can erase data. */
    case NoDrop;

    /** One run at a time: each takes a lock, and one that does not get it changes nothing. */
    case OneRun;

    /** The database is the one that the {@see Connection} names, which then has to name one. */
    case RightDatabase;

    /** On MariaDB, `sql_mode` is strict: a value that does not fit is refused, and not cut. */
    case StrictMode;
}
