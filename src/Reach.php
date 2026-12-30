<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * How far back a {@see Reverter} goes, where no version says it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Reach
{
    /** The last migration that was applied. */
    case Last;

    /** What the last run applied, as far as it is there still. */
    case Batch;

    /** Every migration. */
    case All;
}
