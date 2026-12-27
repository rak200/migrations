<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use InvalidArgumentException;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;

/**
 * How long a statement waits for a lock before it gives up. It is written `10s`, or `none`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class LockTimeout
{
    /** The limit in seconds, or null for none. */
    public ?int $seconds;

    /**
     * Takes the limit as it is written.
     *
     * @throws InvalidArgumentException for anything but `none` or whole seconds, from `1s` to `99999s`
     */
    public function __construct(string $limit)
    {
        // Not 0s, which means no limit to PostgreSQL, and to MariaDB no wait at all.
        if ($limit !== 'none' && !Regex::matches('/^[1-9]\d{0,4}s$/D', $limit)) {
            throw new InvalidArgumentException("How long a statement waits for a lock is written in seconds, such as 10s, or as none for no limit. '{$limit}' is neither.");
        }

        $this->seconds = $limit === 'none' ? null : (int) Str::before($limit, 's');
    }
}
