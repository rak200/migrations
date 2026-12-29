<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * How an {@see Attempt} ended, or that it has not. Its value is what the history holds.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum State: string
{
    /** It began, and nothing says that it ended. With no run going on, it was cut short. */
    case Running = 'running';

    /** Every statement ran, or a person said that the database is as if they had. */
    case Done = 'done';

    /** It failed, and left nothing. */
    case Failed = 'failed';

    /** It failed, and a part of it is there, or can be. */
    case Stopped = 'stopped';
}
