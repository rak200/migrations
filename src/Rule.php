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
    /** A migration drops, renames and truncates nothing. */
    case NoDrop;

    /** The database is the one that the {@see Connection} names, which then has to name one. */
    case RightDatabase;
}
