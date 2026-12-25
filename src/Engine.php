<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * An engine that migrations run on. Its value is the name {@see RawSql} takes its SQL by.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Engine: string
{
    /** MariaDB, and not MySQL. */
    case MariaDB = 'mariadb';

    /** PostgreSQL. */
    case PostgreSQL = 'pgsql';

    /** The oldest version that migrations run on. */
    public function oldest(): string
    {
        return match ($this) {
            self::MariaDB => '10.11',
            self::PostgreSQL => '15',
        };
    }
}
