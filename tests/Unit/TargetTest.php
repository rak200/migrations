<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;

/**
 * @internal
 */
#[CoversClass(Target::class)]
final class TargetTest extends TestCase
{
    #[DataProvider('supported')]
    public function testItTakesAServerMigrationsRunOn(Dialect $dialect, Engine $engine): void
    {
        $target = new Target($dialect);

        $this->assertSame($dialect, $target->dialect);
        $this->assertSame($engine, $target->engine);
    }

    /** @return iterable<string, array{Dialect, Engine}> */
    public static function supported(): iterable
    {
        yield 'the oldest MariaDB' => [new MariaDbDialect('12.3'), Engine::MariaDB];

        yield 'a MariaDB as its server names itself' => [new MariaDbDialect('12.3.4-MariaDB-ubu2404'), Engine::MariaDB];

        yield 'the oldest PostgreSQL' => [new PostgresDialect('18'), Engine::PostgreSQL];

        yield 'a PostgreSQL with a dialect of the project' => [new class('19.0') extends PostgresDialect {}, Engine::PostgreSQL];
    }

    #[DataProvider('unsupported')]
    public function testItRefusesAnyOther(Dialect $dialect, string $message): void
    {
        $this->expectException(UnsupportedTargetException::class);
        $this->expectExceptionMessageIs($message);

        new Target($dialect);
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function unsupported(): iterable
    {
        yield 'a MySQL, as Dialect::fromPdo() gives it' => [new MariaDbDialect(), 'A target needs the version of its server, and this dialect of MariaDB has none. Dialect::fromPdo() gives one like it for MySQL, which is not supported.'];

        yield 'a PostgreSQL of no version' => [new PostgresDialect(), 'A target needs the version of its server, and this dialect of PostgreSQL has none.'];

        yield 'SQLite' => [new SqliteDialect('3.45'), 'Migrations run on MariaDB and on PostgreSQL, and ' . SqliteDialect::class . ' is for neither.'];

        yield 'no engine in particular' => [new DefaultDialect(), 'Migrations run on MariaDB and on PostgreSQL, and ' . DefaultDialect::class . ' is for neither.'];
    }
}
