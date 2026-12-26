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
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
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

        yield 'a MariaDB as its server names itself' => [new MariaDb105Dialect('12.3.4-MariaDB-ubu2404'), Engine::MariaDB];

        yield 'the oldest PostgreSQL' => [new PostgresDialect('18'), Engine::PostgreSQL];

        yield 'a later PostgreSQL' => [new Postgres15Dialect('19.0'), Engine::PostgreSQL];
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
        yield 'a MariaDB too old' => [new MariaDbDialect('11.8.9'), 'Migrations run on MariaDB from 12.3, and this dialect is for 11.8.9.'];

        yield 'a PostgreSQL too old' => [new PostgresDialect('17.12'), 'Migrations run on PostgreSQL from 18, and this dialect is for 17.12.'];

        yield 'a MySQL, as Dialect::fromPdo() gives it' => [new MariaDbDialect(), 'Migrations run on MariaDB from 12.3, and this dialect has no version. Dialect::fromPdo() gives one like it for MySQL, which is not supported.'];

        yield 'a PostgreSQL of no version' => [new PostgresDialect(), 'Migrations run on PostgreSQL from 18, and this dialect has no version.'];

        yield 'SQLite' => [new SqliteDialect('3.45'), 'Migrations run on MariaDB and on PostgreSQL, and ' . SqliteDialect::class . ' is for neither.'];

        yield 'no engine in particular' => [new DefaultDialect(), 'Migrations run on MariaDB and on PostgreSQL, and ' . DefaultDialect::class . ' is for neither.'];
    }
}
