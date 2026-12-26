<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

use function get_debug_type;

/**
 * The server that migrations are rendered for: an engine, at a version.
 *
 * It takes no connection. The dialect of a server is what `Dialect::fromPdo()` gives, and one made
 * by hand, with its version, stands for a server that is not at hand.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Target
{
    /**
     * What migrations run on, for a message to start with.
     *
     * @internal
     */
    public const string SERVERS = 'Migrations run on MariaDB from ' . MariaDbDialect::MINIMUM_VERSION . ' and on PostgreSQL from ' . PostgresDialect::MINIMUM_VERSION;

    /** The dialect's engine. */
    public Engine $engine;

    /**
     * Takes the dialect of a server that migrations run on. A dialect itself refuses a version too old.
     *
     * @throws UnsupportedTargetException for any other engine, MySQL included, and for a dialect with no version
     */
    public function __construct(
        /** The dialect the steps are rendered with, at the server's version. */
        public Dialect $dialect
    ) {
        $this->engine = match (true) {
            $dialect instanceof MariaDbDialect => Engine::MariaDB,
            $dialect instanceof PostgresDialect => Engine::PostgreSQL,
            default => throw new UnsupportedTargetException(
                'Migrations run on MariaDB and on PostgreSQL, and ' . get_debug_type($dialect) . ' is for neither.'
            ),
        };

        // It would render for the oldest version, and the server can be a MySQL.
        if ($dialect->version === null) {
            throw new UnsupportedTargetException(
                "A target needs the version of its server, and this dialect of {$this->engine->name} has none."
                . ($this->engine === Engine::MariaDB ? ' Dialect::fromPdo() gives one like it for MySQL, which is not supported.' : '')
            );
        }
    }
}
