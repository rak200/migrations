<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * Which way an {@see Attempt} goes. Its value is what the history holds.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Direction: string
{
    /** It applies the migration. */
    case Up = 'up';

    /** It undoes the migration. */
    case Down = 'down';
}
