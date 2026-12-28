<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use Closure;
use PDO;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Engine;

use function array_values;
use function getenv;
use function preg_replace;
use function usleep;

/**
 * A test that runs on MariaDB and PostgreSQL, in the `database` group.
 *
 * An engine's DSN is read from `TEST_MARIADB_DSN` or `TEST_POSTGRES_DSN`, and its account from
 * `TEST_DATABASE_USER` and `TEST_DATABASE_PASSWORD`. A case skips without its DSN, which is right
 * on a machine with no engines; the pipeline's database job fails on a skip.
 */
abstract class DatabaseTestCase extends TestCase
{
    /** @return iterable<string, array{Engine}> */
    final public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    /**
     * The connection prepares on the server, as a run will. It waits 5 s for a lock, so that a test
     * with a transaction left open fails, and does not hang.
     *
     * @param null|string $database another database than the one of the DSN
     */
    final protected function connect(Engine $engine, ?string $database = null, ?string $user = null): PDO
    {
        $pdo = new PDO(
            $this->dsn($engine, $database),
            $user ?? (string) getenv('TEST_DATABASE_USER'),
            (string) getenv('TEST_DATABASE_PASSWORD'),
            [PDO::ATTR_EMULATE_PREPARES => false]
        );

        $pdo->exec(match ($engine) {
            Engine::MariaDB => 'SET lock_wait_timeout = 5',
            Engine::PostgreSQL => "SET lock_timeout = '5s'",
        });

        return $pdo;
    }

    /**
     * A connection that can make databases. On MariaDB, the pipeline's own account has rights on one
     * alone, and `root` has the same password.
     */
    final protected function administrator(Engine $engine, ?string $database = null): PDO
    {
        return $this->connect($engine, $database, $engine === Engine::MariaDB ? 'root' : null);
    }

    /**
     * Skips without the engine's DSN.
     *
     * @param null|string $database another database than its own
     */
    final protected function dsn(Engine $engine, ?string $database = null): string
    {
        $variable = match ($engine) {
            Engine::MariaDB => 'TEST_MARIADB_DSN',
            Engine::PostgreSQL => 'TEST_POSTGRES_DSN',
        };
        $dsn = getenv($variable);

        if ($dsn === false) {
            $this->markTestSkipped("{$variable} is not set.");
        }

        return $database === null ? $dsn : (string) preg_replace('~dbname=[^;]+~', "dbname={$database}", $dsn);
    }

    /** @return list<mixed> the one column of a query */
    final protected static function values(PDO $pdo, string $sql): array
    {
        $rows = $pdo->query($sql);

        self::assertNotFalse($rows);

        return array_values($rows->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Whether something is so within 5 s.
     *
     * @param Closure(): bool $is
     */
    final protected static function soon(Closure $is): bool
    {
        for ($i = 0; $i < 250; ++$i) {
            if ($is()) {
                return true;
            }

            usleep(20_000);
        }

        return false;
    }
}
