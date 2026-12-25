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
    /** The dialect's engine. */
    public Engine $engine;

    /**
     * Takes the dialect of a server that migrations run on.
     *
     * @throws UnsupportedTargetException for any other engine, MySQL included, and for a version
     *                                    before the engine's {@see Engine::oldest()}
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

        if ($dialect->versionAtLeast($this->engine->oldest())) {
            return;
        }

        throw new UnsupportedTargetException(
            "Migrations run on {$this->engine->name} from {$this->engine->oldest()}, and this dialect " . match (true) {
                $dialect->version !== null => "is for {$dialect->version}.",
                $this->engine === Engine::MariaDB => 'has no version. Dialect::fromPdo() gives one like it for MySQL, which is not supported.',
                default => 'has no version.',
            }
        );
    }
}
