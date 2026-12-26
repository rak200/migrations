<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Engine;

use function getenv;

/**
 * A test that runs on MariaDB and PostgreSQL, in the `database` group.
 *
 * An engine's DSN is read from `TEST_MARIADB_DSN` or `TEST_POSTGRES_DSN`, and its account from
 * `TEST_DATABASE_USER` and `TEST_DATABASE_PASSWORD`. A case skips without its DSN, which is right
 * on a machine with no engines; the pipeline's database job fails on a skip.
 */
abstract class DatabaseTestCase extends TestCase
{
    /**
     * The connection prepares on the server, as a run will. It waits 5 s for a lock, so that a test
     * with a transaction left open fails, and does not hang.
     */
    final protected function connect(Engine $engine): PDO
    {
        $pdo = new PDO($this->dsn($engine), (string) getenv('TEST_DATABASE_USER'), (string) getenv('TEST_DATABASE_PASSWORD'), [
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec(match ($engine) {
            Engine::MariaDB => 'SET lock_wait_timeout = 5',
            Engine::PostgreSQL => "SET lock_timeout = '5s'",
        });

        return $pdo;
    }

    /** Skips without the engine's DSN. */
    final protected function dsn(Engine $engine): string
    {
        $variable = match ($engine) {
            Engine::MariaDB => 'TEST_MARIADB_DSN',
            Engine::PostgreSQL => 'TEST_POSTGRES_DSN',
        };
        $dsn = getenv($variable);

        if ($dsn === false) {
            $this->markTestSkipped("{$variable} is not set.");
        }

        return $dsn;
    }
}
