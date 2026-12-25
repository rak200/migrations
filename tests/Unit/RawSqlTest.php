<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\RawSql;

/**
 * @internal
 */
#[CoversClass(RawSql::class)]
final class RawSqlTest extends TestCase
{
    public function testItGivesEachEngineItsStatements(): void
    {
        $sql = new RawSql(mariadb: 'SELECT 1', pgsql: ['SELECT 2', 'SELECT 3']);

        $this->assertSame(['SELECT 1'], $sql->statements(Engine::MariaDB));
        $this->assertSame(['SELECT 2', 'SELECT 3'], $sql->statements(Engine::PostgreSQL));
    }

    public function testAnEmptyListIsNothingToRun(): void
    {
        $this->assertSame([], new RawSql(mariadb: [], pgsql: 'SELECT 1')->statements(Engine::MariaDB));
    }

    #[DataProvider('leftOut')]
    public function testItRefusesAnEngineLeftOut(RawSql $sql, Engine $engine, string $message): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs($message);

        $sql->statements($engine);
    }

    /** @return iterable<string, array{RawSql, Engine, string}> */
    public static function leftOut(): iterable
    {
        yield 'PostgreSQL' => [new RawSql(mariadb: 'SELECT 1'), Engine::PostgreSQL, 'The raw SQL has nothing for PostgreSQL. Give it as pgsql:, or an empty list when there is nothing to run there.'];

        yield 'MariaDB' => [new RawSql(pgsql: 'SELECT 1'), Engine::MariaDB, 'The raw SQL has nothing for MariaDB. Give it as mariadb:, or an empty list when there is nothing to run there.'];
    }

    #[DataProvider('blank')]
    public function testItRefusesABlankStatement(RawSql $sql): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessageIs('A statement of the raw SQL for MariaDB is blank. An empty list says that there is nothing to run.');

        $sql->statements(Engine::MariaDB);
    }

    /** @return iterable<string, array{RawSql}> */
    public static function blank(): iterable
    {
        yield 'alone' => [new RawSql(mariadb: '')];

        yield 'in a list' => [new RawSql(mariadb: ['SELECT 1', " \n"])];
    }
}
